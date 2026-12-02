<?php

namespace App\Tests\Functional;

use App\Pay\CheckoutRefused;
use App\Pay\ClientCatalog;
use App\Pay\CyllosCheckoutClient;
use App\Pay\LaunchEntry;
use App\Pay\OrderStatusReader;
use App\Pay\PayClient;
use App\Pay\PayOrder;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** A member sent by Cyclos with a signed link: entry, reserved access, and the automatic return. */
class PayCyclosEntryTest extends WebTestCase
{
    private KernelBrowser $browser;
    private CyllosCheckoutClient&MockObject $cyllos;

    protected function setUp(): void
    {
        $this->browser = static::createClient();
        $this->browser->disableReboot();

        $catalog = $this->createStub(ClientCatalog::class);
        $catalog->method('findBySlug')->willReturnCallback(static fn (string $slug): ?PayClient => match ($slug) {
            'reserved' => new PayClient('reserved', 'Reserved', 5, 250, accessMode: PayClient::ACCESS_CYCLOS_ONLY, returnDelay: 20),
            'open' => new PayClient('open', 'Open', 5, 250),
            default => null,
        });
        self::getContainer()->set(ClientCatalog::class, $catalog);

        $this->cyllos = $this->createMock(CyllosCheckoutClient::class);
        self::getContainer()->set(CyllosCheckoutClient::class, $this->cyllos);
    }

    public function testAReservedClientRefusesAVisitorWithoutALink(): void
    {
        $this->browser->request('GET', '/reserved');

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorExists('.alert');
        self::assertSelectorNotExists('input[type=email]');
    }

    public function testALinkTakesTheMemberStraightToTheAmountWithTheirAccountKnown(): void
    {
        $this->cyllos->expects(self::once())->method('redeemLaunch')->with('reserved', 'v1.token', self::anything())
            ->willReturn(new LaunchEntry(str_repeat('a', 32), 'eric@example.com', 'Eric', 'individual'));

        $this->browser->request('GET', '/reserved/entree?t=v1.token');

        self::assertResponseRedirects('/reserved/montant');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'eric@example.com');
    }

    public function testTheEntryIdTravelsWithThePaymentStart(): void
    {
        $this->cyllos->method('redeemLaunch')->willReturn(new LaunchEntry(str_repeat('a', 32), 'eric@example.com', 'Eric', 'individual'));
        $this->cyllos->expects(self::once())->method('start')
            ->with('reserved', 'eric@example.com', 2000, self::anything(), str_repeat('a', 32))
            ->willReturn('https://checkout.stripe.com/c/pay/cs_test_1');

        $this->browser->request('GET', '/reserved/entree?t=v1.token');
        $crawler = $this->browser->followRedirect();
        $this->browser->submit($crawler->selectButton('Continuer')->form(['form[amount]' => '20']));
        $crawler = $this->browser->followRedirect();
        $this->browser->submit($crawler->filter('form')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $this->browser->getResponse()->headers->get('Location'));
    }

    public function testARefusedLinkShowsAnAccessPageAndOpensNothing(): void
    {
        $this->cyllos->method('redeemLaunch')->willThrowException(new CheckoutRefused('launch_invalid'));

        $this->browser->request('GET', '/reserved/entree?t=bad');
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('.alert', "n'est plus valable");

        $this->browser->request('GET', '/reserved/montant');
        self::assertResponseRedirects();
    }

    public function testEntryWithoutATokenIsRefused(): void
    {
        $this->cyllos->expects(self::never())->method('redeemLaunch');

        $this->browser->request('GET', '/reserved/entree');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOpenClientStillShowsTheEmailStep(): void
    {
        $this->browser->request('GET', '/open');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[type=email]');
    }

    private function returnPage(?string $returnUrl, string $creditStatus = 'credited'): void
    {
        $reader = $this->createStub(OrderStatusReader::class);
        $reader->method('find')->willReturn(new PayOrder('S-ABCDEFGHJK', 2000, 'paid', $creditStatus, null, $returnUrl));
        self::getContainer()->set(OrderStatusReader::class, $reader);
        $this->browser->request('GET', '/reserved/retour/S-ABCDEFGHJK');
    }

    public function testAfterTheCreditTheMemberIsSentBackToCyclosAfterTheConfiguredDelay(): void
    {
        $this->returnPage('https://cyclos.example/ssalsa/mobile-redirect/externalRedirect?id=1&token=abc');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('meta[http-equiv=refresh][content^="20;url=https://cyclos.example/"]');
        self::assertSelectorExists('.return__bar');
        self::assertSelectorExists('a.return__link[href^="https://cyclos.example/"]');
    }

    public function testNoReturnWithoutAnAddress(): void
    {
        $this->returnPage(null);

        self::assertSelectorNotExists('.return__bar');
    }

    public function testNoReturnBeforeTheCredit(): void
    {
        $this->returnPage('https://cyclos.example/back', 'processing');

        self::assertSelectorNotExists('.return__bar');
        self::assertSelectorExists('meta[http-equiv=refresh][content="5"]');
    }

    public function testTheThemeSheetCarriesTheReturnDelay(): void
    {
        $this->browser->request('GET', '/reserved/theme.css');

        self::assertStringContainsString('animation-duration: 20s', $this->browser->getResponse()->getContent());
    }
}
