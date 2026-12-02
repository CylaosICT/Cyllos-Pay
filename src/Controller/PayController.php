<?php

namespace App\Controller;

use App\Pay\CheckoutRefused;
use App\Pay\CheckoutUnavailable;
use App\Pay\ClientCatalog;
use App\Pay\CyllosCheckoutClient;
use App\Pay\OrderStatusReader;
use App\Pay\PayClient;
use App\Pay\PayFlow;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The public payment interface, as a guided flow:
 *   1. e-mail of the account to top up   (/{slug})
 *   2. confirmation that the account exists  (/{slug}/confirmer)
 *   3. amount                              (/{slug}/montant)
 *   4. summary, then the hosted payment page (Stripe or HelloAsso)    (/{slug}/recapitulatif)
 *   5. follow-up until the Cyclos account is credited (/{slug}/retour/{ref})
 *
 * Nothing here touches Stripe or Cyclos: account checks and the payment start
 * are signed calls to Cyllos, which re-validates everything and later credits
 * the Cyclos account itself.
 */
class PayController extends AbstractController
{
    private const SLUG = '[a-z0-9][a-z0-9-]{0,99}';

    /** Up to this many amounts are shown as tiles; more become a drop-down. */
    private const MAX_TILES = 6;

    private const STEP_ROUTES = [
        PayFlow::STEP_EMAIL => 'pay_form',
        PayFlow::STEP_CONFIRM => 'pay_confirm',
        PayFlow::STEP_AMOUNT => 'pay_amount',
        PayFlow::STEP_SUMMARY => 'pay_summary',
    ];

    public function __construct(
        private readonly ClientCatalog $clients,
        private readonly OrderStatusReader $orders,
        private readonly CyllosCheckoutClient $cyllos,
        private readonly PayFlow $flow,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $payAttemptLimiter,
    ) {
    }

    /** Landing page: explains the principle to visitors who arrive without a client slug. */
    #[Route(path: '/', name: 'pay_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->render('pay/home.html.twig');
    }

    /** The client's colours, as a stylesheet (no inline style: the CSP forbids it). */
    #[Route(path: '/{slug}/theme.css', name: 'pay_theme', requirements: ['slug' => self::SLUG], methods: ['GET'])]
    public function theme(string $slug): Response
    {
        $response = new Response($this->client($slug)->themeCss() . $this->client($slug)->returnCss(), Response::HTTP_OK, ['Content-Type' => 'text/css; charset=UTF-8']);
        $response->setPrivate();
        $response->setMaxAge(60);

        return $response;
    }

    /**
     * A member arrives from Cyclos with a link signed by Cyclos. Cyllos verifies it (and uses it up);
     * the member then continues straight to the amount, their account already known, and the link
     * disappears from the address bar.
     */
    #[Route(path: '/{slug}/entree', name: 'pay_entry', requirements: ['slug' => self::SLUG], methods: ['GET'])]
    public function entry(Request $request, string $slug): Response
    {
        $client = $this->client($slug);
        $token = $request->query->get('t');
        $error = $this->throttled($request);

        if ($error === null && \is_string($token) && $token !== '') {
            try {
                $this->flow->startFromLaunch($slug, $this->cyllos->redeemLaunch($slug, $token, $this->payerIp($request)));

                return $this->redirectToRoute('pay_amount', ['slug' => $slug]);
            } catch (CheckoutRefused $e) {
                $this->logger->info('Cyllos refused the Cyclos entry: ' . $e->reason);
                $error = $e->userMessage();
            } catch (CheckoutUnavailable $e) {
                $error = $this->unavailable($e);
            }
        }

        return $this->launchRequired($client, $error);
    }

    /** Step 1: which account? */
    #[Route(path: '/{slug}', name: 'pay_form', requirements: ['slug' => self::SLUG], methods: ['GET', 'POST'])]
    public function email(Request $request, string $slug): Response
    {
        $client = $this->client($slug);

        // A client reserved to Cyclos has no "type your e-mail" step: members come in through /entree.
        if ($client->isCyclosOnly() && $this->flow->launchId($slug) === null) {
            return $this->launchRequired($client);
        }

        if ($request->isMethod('GET') && !$request->query->has('annule')) {
            $this->flow->reset($slug);
        }

        $form = $this->createFormBuilder(null, ['csrf_token_id' => 'pay_email'])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail de votre compte',
                'attr' => ['autocomplete' => 'email', 'maxlength' => 255],
                'constraints' => [new Assert\NotBlank(message: 'Saisissez votre adresse e-mail.'), new Assert\Email(message: "Cette adresse e-mail n'est pas valide."), new Assert\Length(max: 255)],
            ])
            ->getForm();
        $form->handleRequest($request);
        $error = null;

        if ($form->isSubmitted() && $form->isValid()) {
            $email = trim((string) $form->get('email')->getData());
            $error = $this->throttled($request);

            if ($error === null) {
                try {
                    $type = $this->cyllos->checkAccount($slug, $email, $this->payerIp($request));
                    $this->flow->startWithAccount($slug, $email, $type);

                    if (!$client->showConfirmStep) {
                        // This client skips the "is it the right account?" step.
                        $this->flow->confirm($slug);

                        return $this->redirectToRoute('pay_amount', ['slug' => $slug]);
                    }

                    return $this->redirectToRoute('pay_confirm', ['slug' => $slug]);
                } catch (CheckoutRefused $e) {
                    $this->logger->info('Cyllos refused the request: ' . $e->reason);
                    $error = $e->userMessage();
                } catch (CheckoutUnavailable $e) {
                    $error = $this->unavailable($e);
                }
            }
        }

        return $this->page('pay/email.html.twig', $client, PayFlow::STEP_EMAIL, $form, $error, [
            'cancelled' => $request->query->has('annule'),
        ]);
    }

    /** Step 2: is this the right account? */
    #[Route(path: '/{slug}/confirmer', name: 'pay_confirm', requirements: ['slug' => self::SLUG], methods: ['GET', 'POST'])]
    public function confirm(Request $request, string $slug): Response
    {
        $client = $this->client($slug);
        if ($this->flow->reachableStep($slug) < PayFlow::STEP_CONFIRM) {
            return $this->redirectToStep($slug, PayFlow::STEP_EMAIL);
        }

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('pay_confirm', (string) $request->request->get('_token'))) {
            if ($request->request->get('action') === 'change') {
                $this->flow->reset($slug);

                return $this->redirectToRoute('pay_form', ['slug' => $slug]);
            }
            $this->flow->confirm($slug);

            return $this->redirectToRoute('pay_amount', ['slug' => $slug]);
        }

        return $this->page('pay/confirm.html.twig', $client, PayFlow::STEP_CONFIRM, null, null, [
            'email' => $this->flow->email($slug),
            'accountType' => $this->flow->accountType($slug),
        ]);
    }

    /** Step 3: how much? */
    #[Route(path: '/{slug}/montant', name: 'pay_amount', requirements: ['slug' => self::SLUG], methods: ['GET', 'POST'])]
    public function amount(Request $request, string $slug): Response
    {
        $client = $this->client($slug);
        if ($this->flow->reachableStep($slug) < PayFlow::STEP_AMOUNT) {
            return $this->redirectToStep($slug, $this->flow->reachableStep($slug));
        }

        $current = $this->flow->amountCents($slug);

        if ($client->isFixed()) {
            // A single amount, not editable: the step just shows it and asks to go on.
            $form = $this->createFormBuilder(null, ['csrf_token_id' => 'pay_amount'])->getForm();
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $this->flow->setAmount($slug, (int) $client->fixedOffer()?->paidCents);

                return $this->redirectToRoute('pay_summary', ['slug' => $slug]);
            }
        } elseif ($client->isList()) {
            // One of the amounts the client offers: tiles for a few, a drop-down for many.
            $choices = [];
            foreach ($client->offers as $offer) {
                $choices[PayClient::moneyShort($offer->paidCents) . ($offer->hasDifferentCredit() ? ' → ' . $client->creditShort($offer->paidCents, $offer->creditCents) : '')] = $offer->paidCents;
            }
            $form = $this->createFormBuilder(['offer' => $current !== null && $client->offerFor($current) !== null ? $current : null], ['csrf_token_id' => 'pay_amount'])
                ->add('offer', ChoiceType::class, [
                    'label' => 'Montant',
                    'choices' => $choices,
                    'expanded' => \count($choices) <= self::MAX_TILES,
                    'placeholder' => 'Choisissez un montant',
                    'invalid_message' => 'Choisissez un montant de la liste.',
                    'constraints' => [new Assert\NotBlank(message: 'Choisissez un montant.')],
                ])
                ->getForm();
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid() && $client->offerFor((int) $form->get('offer')->getData()) !== null) {
                $this->flow->setAmount($slug, (int) $form->get('offer')->getData());

                return $this->redirectToRoute('pay_summary', ['slug' => $slug]);
            }
        } else {
            // A quick-amount chip is a submit button of the same form (no script on this site).
            $form = $this->createFormBuilder(['amount' => $current !== null ? $current / 100 : null], ['csrf_token_id' => 'pay_amount'])
                ->add('amount', NumberType::class, [
                    'label' => 'Montant (€)',
                    'scale' => 2,
                    'html5' => true,
                    'attr' => ['min' => $client->minAmount, 'max' => $client->maxAmount, 'step' => '0.01', 'inputmode' => 'decimal'],
                    'constraints' => [
                        new Assert\NotBlank(message: 'Saisissez un montant.'),
                        new Assert\Range(min: $client->minAmount, max: $client->maxAmount, notInRangeMessage: 'Le montant doit être compris entre {{ min }} € et {{ max }} €.'),
                    ],
                ])
                ->getForm();
            $quick = $request->isMethod('POST') ? (string) $request->request->get('quick', '') : '';
            if ($quick !== '' && ctype_digit($quick) && \in_array((int) $quick, $client->suggestedAmounts(), true)
                && $this->isCsrfTokenValid('pay_amount', (string) ($request->request->all('form')['_token'] ?? ''))) {
                $this->flow->setAmount($slug, (int) $quick * 100);

                return $this->redirectToRoute('pay_summary', ['slug' => $slug]);
            }
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                $this->flow->setAmount($slug, (int) round(((float) $form->get('amount')->getData()) * 100));

                return $this->redirectToRoute('pay_summary', ['slug' => $slug]);
            }
        }

        return $this->page('pay/amount.html.twig', $client, PayFlow::STEP_AMOUNT, $form, null, ['email' => $this->flow->email($slug)]);
    }

    /** Step 4: summary, then Stripe. */
    #[Route(path: '/{slug}/recapitulatif', name: 'pay_summary', requirements: ['slug' => self::SLUG], methods: ['GET', 'POST'])]
    public function summary(Request $request, string $slug): Response
    {
        $client = $this->client($slug);
        if ($this->flow->reachableStep($slug) < PayFlow::STEP_SUMMARY) {
            return $this->redirectToStep($slug, $this->flow->reachableStep($slug));
        }

        $email = (string) $this->flow->email($slug);
        $amountCents = (int) $this->flow->amountCents($slug);
        $offer = $client->offerFor($amountCents);
        if ($offer === null) {
            // The client's amount rules changed since the amount was chosen.
            return $this->redirectToRoute('pay_amount', ['slug' => $slug]);
        }
        $error = null;

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('pay_summary', (string) $request->request->get('_token'))) {
            $error = $this->throttled($request);

            if ($error === null) {
                try {
                    return new RedirectResponse($this->cyllos->start($slug, $email, $amountCents, $this->payerIp($request), $this->flow->launchId($slug)), Response::HTTP_SEE_OTHER);
                } catch (CheckoutRefused $e) {
                    $this->logger->info('Cyllos refused the payment start: ' . $e->reason);
                    // The account or the amount no longer holds: send the payer back to fix it.
                    if ($e->reason === 'invalid_amount') {
                        return $this->redirectToRoute('pay_amount', ['slug' => $slug]);
                    }
                    if (\in_array($e->reason, ['account_not_found', 'account_not_eligible', 'invalid_email', 'launch_required', 'launch_expired', 'launch_quota', 'launch_invalid'], true)) {
                        $this->flow->reset($slug);
                    }
                    $error = $e->userMessage();
                } catch (CheckoutUnavailable $e) {
                    $error = $this->unavailable($e);
                }
            }
        }

        return $this->page('pay/summary.html.twig', $client, PayFlow::STEP_SUMMARY, null, $error, [
            'email' => $email,
            'accountType' => $this->flow->accountType($slug),
            'amountCents' => $amountCents,
            'offer' => $offer,
        ]);
    }

    /** Step 5: back from the payment page, follow the order until the Cyclos credit. */
    #[Route(path: '/{slug}/retour/{reference}', name: 'pay_return', requirements: ['slug' => self::SLUG, 'reference' => '[SH]-[A-Z0-9]{10}'], methods: ['GET'])]
    public function return(Request $request, string $slug, string $reference): Response
    {
        $client = $this->client($slug);
        $order = $this->orders->find($slug, $reference);

        // HelloAsso Checkout: the payer is back from HelloAsso, have Cyllos read the order back now.
        if ($order !== null && $order->status === 'pending' && $client->isHelloAsso()) {
            $this->cyllos->verify($slug, $reference, $request->getClientIp() ?? 'unknown');
            $order = $this->orders->find($slug, $reference) ?? $order;
        }

        // Steps the payer already watched complete are shown as done at once (e.g. after the
        // automatic refresh); only newly completed ones play the validation animation.
        $seen = $order === null ? 0 : $this->flow->seenSteps($reference);
        $response = $this->render('pay/return.html.twig', ['client' => $client, 'order' => $order, 'seen' => $seen]);
        if ($order !== null) {
            $this->flow->markSeen($reference, $order->reachedSteps());
        }
        if ($order !== null && $order->status === 'paid') {
            // The payment is done: the in-progress flow state has no further use.
            $this->flow->reset($slug);
        }

        return $response;
    }

    /** The page is reserved to members sent by Cyclos (or their link is no longer valid). */
    private function launchRequired(PayClient $client, ?string $error = null): Response
    {
        return $this->render('pay/launch_required.html.twig', ['client' => $client, 'error' => $error], new Response(status: Response::HTTP_FORBIDDEN));
    }

    private function client(string $slug): PayClient
    {
        return $this->clients->findBySlug($slug) ?? throw $this->createNotFoundException();
    }

    private function redirectToStep(string $slug, int $step): RedirectResponse
    {
        return $this->redirectToRoute(self::STEP_ROUTES[$step], ['slug' => $slug]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function page(string $template, PayClient $client, int $step, ?FormInterface $form, ?string $error, array $context = []): Response
    {
        $failed = $error !== null || ($form !== null && $form->isSubmitted() && !$form->isValid());

        return $this->render($template, $context + ['client' => $client, 'step' => $step, 'form' => $form, 'error' => $error], new Response(status: $failed ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function throttled(Request $request): ?string
    {
        return $this->payAttemptLimiter->create($this->payerIp($request))->consume()->isAccepted()
            ? null
            : (new CheckoutRefused('rate_limited'))->userMessage();
    }

    private function unavailable(CheckoutUnavailable $e): string
    {
        $this->logger->error('Cyllos call failed: ' . $e->getMessage());

        return (new CheckoutRefused('unavailable'))->userMessage();
    }

    private function payerIp(Request $request): string
    {
        return $request->getClientIp() ?? 'unknown';
    }
}
