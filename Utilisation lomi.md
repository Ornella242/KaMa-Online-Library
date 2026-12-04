# Utilisation lomi. : Mobile Money (KaMa)

lomi. remplace PawaPay. Sur chaque page de paiement, le client choisit entre :

- **Carte bancaire** : Stripe, en EUR ;
- **Mobile Money** : lomi., en FCFA (Wave, MTN Mobile Money et les autres opérateurs de la zone FCFA).

## Paiements concernés

| Paiement | Page | Méthodes |
|---|---|---|
| Achat de livres | `/commande/{order}/paiement` | Stripe ou lomi. |
| Frais de publication (écrivain et admin) | dépôt du livre | Stripe ou lomi. |
| Sponsoring | `/writer/sponsorships/{id}/payment` | Stripe ou lomi. |
| Audiobook | `/writer/books/{book}/audiobook/payment` | Stripe ou lomi. |

## Montants

Les prix KaMa restent en **EUR**. Au moment du paiement lomi., le montant est converti avec la parité fixe du franc CFA :

```
1 EUR = 655,957 FCFA (arrondi au franc près)
```

Il n'y a plus besoin d'API de taux de change (CurrencyFreaks est supprimé).

## Flux

```
Page de paiement → POST (method=lomi) → session lomi. (POST /checkout-sessions)
   → client redirigé vers checkout_url (pay.lomi.africa)
   → retour : GET /paiement/lomi/retour/{reference}
   → webhook : POST /webhooks/lomi
   → vérification serveur : GET /checkout-sessions/{id} (statut + montant)
   → livraison (PaymentFulfillmentService, payment_method = "lomi")
```

Chaque session est enregistrée dans la table `lomi_checkouts`. La livraison n'a lieu qu'une fois, même si le retour client et le webhook arrivent en même temps.

Le contenu du webhook n'est jamais cru tel quel : il sert seulement à retrouver la session. Le statut est toujours relu auprès de l'API lomi. avant de livrer.

## Configuration

1. Créer un compte sur [dashboard.lomi.africa](https://dashboard.lomi.africa) et compléter la vérification (KYC).
2. Copier la clé secrète de **test** (`lomi_sk_test_…`).
3. Dans `.env` :

   ```env
   LOMI_SECRET_KEY=lomi_sk_test_xxx
   LOMI_CURRENCY=XOF
   ```

   La clé choisit l'environnement : `lomi_sk_test_…` utilise `https://sandbox.api.lomi.africa` et `lomi_sk_live_…` utilise `https://api.lomi.africa`. `LOMI_BASE_URL` permet de forcer l'hôte si besoin.
4. Lancer la migration :

   ```bash
   php artisan migrate
   ```

5. Déclarer le webhook dans le dashboard lomi. :
   - URL : `https://VOTRE-DOMAINE/webhooks/lomi` (en local, passer par un tunnel, par exemple ngrok) ;
   - événements : `PAYMENT_SUCCEEDED`, `PAYMENT_FAILED`.
6. Pour passer en production : demander l'activation live sur `dashboard.lomi.africa/connect/go-live`, puis remplacer la clé par `lomi_sk_live_…`.

L'état de la configuration est visible dans **Admin → Réglages → Mobile Money**.

## Tests

```bash
php artisan test --filter=LomiPaymentTest
```

Docs lomi. : [Checkout](https://docs.lomi.africa/build/accept/checkout) · [Vérifier un paiement](https://docs.lomi.africa/build/reliability/verify-payments) · [API](https://docs.lomi.africa/api)
