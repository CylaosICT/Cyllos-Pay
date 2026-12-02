# cyllos-pay — site de paiement public (site B)

Interface publique de paiement de Cyllos pour les clients **Stripe** et **HelloAsso Checkout** :
la personne saisit l'e-mail de son compte en monnaie locale (Cyclos) et un montant, puis est
redirigée vers la page de paiement hébergée par Stripe (Checkout, pleine page) ou par HelloAsso,
selon le prestataire choisi pour le client dans Cyllos. Au retour, elle voit le statut de sa commande.
Le parcours est identique ; seuls la redirection et quelques libellés changent.

Ce site est volontairement **sans pouvoir** : il n'a ni clé Stripe, ni accès à Cyclos, ni accès
aux tables de Cyllos.

```
Payeur ──> cyllos-pay ──(appel signé HMAC)──> Cyllos /internal/checkout ──> Stripe
              │                                          ▲
              └── lecture seule (2 vues SQL) ────────────┘ base MariaDB unique
```

## Parcours guidé

| Étape | URL | Ce qui se passe |
| --- | --- | --- |
| 1. Compte | `/{slug}` | La personne saisit l'e-mail de son compte. Cyllos vérifie (`/internal/account-check`) qu'un compte Cyclos existe et peut être crédité. `?annule=REF` : paiement annulé. |
| 2. Confirmation | `/{slug}/confirmer` | Affiche l'e-mail et le type de compte (particulier / professionnel) ; « Oui, continuer » ou « changer d'adresse ». |
| 3. Montant | `/{slug}/montant` | Montant en euros, borné par les min/max du client. |
| 4. Paiement | `/{slug}/recapitulatif` | Récapitulatif, puis redirection vers la page de paiement hébergée par Stripe. |
| 5. Suivi | `/{slug}/retour/{reference}` | Retour de Stripe, rafraîchi toutes les 5 s : paiement → crédit du compte → terminé (ou « crédit à traiter par l'équipe »). |

`{slug}` est le slug du client dans Cyllos. Un client inconnu ou inactif → 404 (les clients « HelloAsso » à formulaire, sans Checkout, n'utilisent pas ce site). Une
étape n'est accessible qu'une fois la précédente faite (état gardé en session, par client).

**HelloAsso Checkout** : au retour du payeur, la page demande à Cyllos (`POST /internal/checkout-verify`, signé)
de relire la commande auprès de HelloAsso et de la régler si elle est payée, sans attendre la notification de HelloAsso.
Les paramètres ajoutés par HelloAsso à l'URL de retour ne sont jamais crus. La référence des commandes
HelloAsso commence par `H-` (`S-` pour Stripe).

Le crédit du compte Cyclos est fait **par Cyllos**, jamais par ce site : celui-ci ne fait
qu'afficher l'avancement (`credit_status` de la vue `pay_order_view`).
## Mise en place

1. Côté Cyllos : appliquer les migrations (elles créent les deux vues), définir
   `PAY_INTERNAL_SECRET` (long secret aléatoire) et `PAY_SITE_BASE_URL` (URL publique de ce site).
2. Créer l'utilisateur MariaDB restreint avec `docs/PAY_SITE_DB.sql` (dépôt Cyllos).
3. Ici, `.env.local` :

   ```
   APP_ENV=prod
   APP_SECRET=<aléatoire>
   CYLLOS_BASE_URL=https://cyllos.exemple.fr
   PAY_INTERNAL_SECRET=<le même secret que côté Cyllos>
   DATABASE_URL="mysql://cyllos_pay:<mot de passe>@127.0.0.1:3306/cyllos?serverVersion=11.4.0-MariaDB&charset=utf8mb4"
   ```

4. `composer install --no-dev --optimize-autoloader`, servir `public/` en HTTPS uniquement.
5. Derrière un reverse proxy, déclarer `framework.trusted_proxies` : l'IP du payeur
   (`getClientIp()`) est transmise à Cyllos pour la limitation de débit par IP.

## Personnalisation par client

Chaque client règle depuis le back-office de Cyllos : couleurs, logo, police, coins, fond animé, textes (titre, introduction, bouton, succès, aide), étape de confirmation et montants rapides. Le site lit ces réglages dans `pay_client_view` ; les valeurs « look » passent par des attributs `data-*` de `<body>` (liste blanche) stylés dans `public/css/pay.css`, les couleurs par `/{slug}/theme.css`. Les animations sont en CSS pur et désactivées avec `prefers-reduced-motion`.

## Mise à jour depuis le back-office

Après une première installation à la main (`install.sh`), les mises à jour se font depuis Cyllos, page « Mises à jour » : routes signées `POST /internal/update/status` et `/internal/update/deploy` (même secret `PAY_INTERNAL_SECRET`), qui lancent `deploy/self-update.sh` sous l'utilisateur PHP-FPM. Le dépôt doit donc être lisible et modifiable par cet utilisateur (`cyllospay`) et `git pull` doit marcher sans mot de passe pour lui. Dépôt privé : le jeton GitHub (fine-grained, *Contents : lecture seule* sur ce dépôt) se saisit depuis Cyllos, page « Mises à jour » ; il est transmis par `POST /internal/update/token` (signé) et gardé dans `var/github-token.json` (0600), puis passé à git par variables d'environnement uniquement. Pas besoin de l'écrire dans `.env.local`. `deploy/update.sh` (root) reste disponible en secours et n'utilise pas ce jeton. L'URL de la feuille de style porte sa date de modification (`asset_v`) : plus de CSS périmée gardée par le navigateur ou Cloudflare.

## Sécurité

- En-têtes stricts (CSP `default-src 'none'`, `frame-ancestors 'none'`, `no-store`, etc.).
- Jeton CSRF sur le formulaire, limitation à 10 tentatives / 10 min / IP (Cyllos en applique
  d'autres, par IP et par e-mail).
- Les erreurs techniques ne sont jamais détaillées au payeur (journalisées seulement).
- Limite connue : l'appel signé n'a pas de nonce ; un appel capturé pourrait être rejoué dans
  la fenêtre de 5 minutes. Piste : Cloudflare Turnstile sur le formulaire contre l'abus automatisé.

## Développement

```bash
composer install
php bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/php-cs-fixer fix --dry-run
```

Les tests n'ont besoin ni de base de données ni de Cyllos : le catalogue, la lecture des
commandes et le client HTTP vers Cyllos sont remplacés par des doublures.
