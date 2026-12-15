# UPGRADE FROM `2.2` TO `3.0`

## Required actions

1. **Require the plugin in `^3.0`, with Sylius 2.2.9 or later.**

   ```bash
   composer require sylius/paypal-plugin:^3.0
   ```

   `sylius/sylius` is now required in `^2.2.9`, as the admin payment method pages rely on the
   `sylius_has_payment_method_with_gateway_factory` Twig function, the
   `@SyliusAdmin/shared/helper/payment_method_icon.html.twig` template, the payment method icons and the payment
   method list styles of Sylius Admin. Removed with it:

   - `Sylius\PayPalPlugin\Twig\PaymentMethodGatewayFactoryExtension` and its
     `sylius_paypal.twig.extension.payment_method_gateway_factory` service, which provided the Twig function below
     Sylius 2.2.9
   - the `sylius_paypal.admin.legacy_paypal_payment_method_row` parameter and the `legacy_paypal_row` var of the
     `name` field of the `sylius_admin_payment_method` grid; the PayPal row on the payment method list always
     shows the PayPal logo, mode and payment methods
   - the PayPal, Venmo, Apple Pay, Google Pay, Visa, Mastercard and American Express SVGs of the plugin's
     `app.admin` build; `@SyliusPayPalPlugin/admin/shared/helper/payment_method_icon.html.twig` renders them from
     Sylius Admin again and keeps only the Pay Later and Trustly ones

   The plugin now requires `symfony/clock`. `phpseclib/phpseclib` and `symfony/mailer` are no longer required;
   require them in your application if your code uses them.

1. **Remove the import of the 2.x webhook route and import the Sylius notify routes.**

   `@SyliusPayPalPlugin/config/routes/webhook.yaml` has been removed. A shop importing
   `@SyliusPayPalPlugin/config/routes.yaml` needs no change; a shop importing the files under `config/routes/` one by
   one has to remove the import of `webhook.yaml`, or the application no longer boots.

   PayPal webhooks are now accepted on Sylius' `sylius_payment_method_notify` route (`/payment-methods/{code}`). Make
   sure your application imports it, as Sylius-Standard does in `config/routes/sylius_shop.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Without it, the plugin cannot generate the webhook URL, so `sylius-paypal:register-webhook-event-types` and the
   onboarding fail.

1. **Rebuild the assets.**

   The shop Stimulus controllers and the admin entrypoint of the plugin have changed. The shop package is installed
   from `file:vendor/sylius/paypal-plugin/assets/shop` (see UPGRADE-2.2.md), and its version has not changed, so the
   package manager keeps the 2.x copy in `node_modules` until it is reinstalled. Reinstall it, rebuild the assets and
   clear the cache:

   ```bash
   yarn install --force
   yarn build
   bin/console cache:clear
   ```

   Without it, the payment page runs the 2.x scripts against the 3.0 templates, and the admin has no script for the
   onboarding and permissions windows, so the "Update PayPal permissions" step below cannot be done.

1. **Generate the payment encryption key.**

   Generate the key Sylius encrypts payment data with, unless the store already has one, and point
   `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH` at it:

   ```bash
   bin/console sylius:payment:generate-key
   ```

1. **Run the migrations.**

   ```bash
   bin/console doctrine:migrations:migrate
   ```

   The plugin adds three pairs of migrations, one for MySQL and one for PostgreSQL:

   - `Version20261014120000` / `Version20261014120001` delete the cached PayPal access tokens and keep one per payment
     method (see "The access token is cached for the lifetime PayPal gives it, in one row per payment method");
   - `Version20261015120000` / `Version20261015120001` add the `sylius_paypal_plugin_webhook_event` table (see
     "PayPal webhook events are stored, so a duplicate delivery has one effect");
   - `Version20261104120000` / `Version20261104120001` move the PayPal gateway configs off Payum, as described below.

   `Version20261104120000` (MySQL) and `Version20261104120001` (PostgreSQL) set `use_payum` to `false` on every
   PayPal gateway config still on Payum, together with its `use_authorize` key. 2.x always saved `use_authorize` as
   `true`, but it never meant a PayPal authorization; in 3.0 it makes the payment method authorize, so the
   migrations keep these payment methods capturing. A PayPal gateway config already off Payum keeps its strategy.
   Until the migrations run, a PayPal payment method still on Payum has no payment page. The migrations also drop
   the `reports_sftp_username` and `reports_sftp_password` keys of these configs (see "The SFTP payouts report
   download has been removed") and store the mode of every PayPal gateway config without the `sandbox` key (see
   "The mode of a PayPal payment method is stored in its gateway config and set by the onboarding"). Keep
   `SYLIUS_PAYPAL_SANDBOX_ENABLED`, or the `sylius_paypal.sandbox` option, as it was in 2.x until they have run.
   The value is read when the container is compiled, so it must also be set where the cache is built or warmed
   up, as in a Docker image build; a cache built without it makes the migrations store the default, sandbox, on
   every PayPal payment method.

1. **Encrypt the PayPal gateway configs.**

   ```bash
   bin/console sylius-paypal:encrypt-gateway-configs
   ```

   Sylius encrypts the gateway config of a payment method that does not use Payum, but the configs saved under
   Payum are in plain text. Sylius still reads them unless `sylius_payment.encryption.strict_mode` is enabled,
   and would encrypt each of them only the next time it is saved; the command encrypts them all at once. It
   skips the configs that are already encrypted and does nothing when `sylius_payment.encryption.enabled` is
   `false` or `sylius_payment.encryption.disabled_for_factories` lists `sylius_paypal`. Without the encryption key
   it stops and leaves the configs as they were. A config Payum encrypted
   (`payum.dynamic_gateways.encryption.defuse_secret_key`) is decrypted with the Payum key first, so keep that key
   configured until the command has run. Make any change to a PayPal gateway config in the database before this
   step; the migrations already store its mode (see "The mode of a PayPal payment method is stored in its
   gateway config and set by the onboarding").

1. **Move the PayPal webhooks to the `/payment-methods/{code}` endpoint.**

   ```bash
   bin/console sylius-paypal:register-webhook-event-types
   ```

   See "PayPal webhooks are registered on the `/payment-methods/{code}` endpoint of their payment method" for
   what to set up before running it and what it reports. It also stores the URL and the events of each webhook,
   so the admin stops showing "Webhook state unknown" for the payment method (see "The admin shows the state of
   the webhook of a PayPal payment method from its gateway config").

1. **Settle the payments that were in progress.**

   ```bash
   bin/console sylius-paypal:settle-payments
   ```

   A payment whose capture was pending, or a Trustly payment whose payer was at the bank, is completed once PayPal
   has captured it. A payment the buyer had not paid yet gets a new PayPal order on the payment page.

   A payment whose buyer was still in the PayPal window stays `processing` until the buyer is done. Once the buyer
   approves the PayPal order created by 2.x, the plugin captures it (or authorizes it, when 2.x created it to be
   authorized): from the `CHECKOUT.ORDER.APPROVED` webhook, from this command, or from the 2.x payment page the
   buyer kept open. Once PayPal voids the order, or no longer returns it 72 hours after the payment last changed,
   this command cancels the payment and the order gets a new one, which the buyer pays on the order page. Keep
   running the command until no such payment is left. Before the first run, make sure each PayPal payment method
   points at the PayPal environment (sandbox or live) its 2.x orders were created in: PayPal does not return an
   order looked up in the other environment, so the command would cancel these payments once the 72 hours have
   passed. See "The 2.x shop URLs of the PayPal checkout lead to the 3.0 checkout".

1. **Update the PayPal permissions of every PayPal payment method in the admin.**

   A PayPal payment method connected on 2.x is flagged with "PayPal permissions unknown" on the payment method list.
   On its edit page, click "Update PayPal permissions" in that alert. The seller logs in to PayPal with that account
   and consents to the permissions, as 2.x never asked for the vaulting features. The payment method keeps its
   credentials and webhook.

   This step cannot be scripted, as PayPal asks the seller for the consent in the window opened from the payment
   method. Until then, the payment methods keep working with the permissions they had, but Apple Pay and Google Pay
   need their capability to be active in the PayPal account. See "The scope a PayPal payment method is onboarded
   with is stored in its gateway config".

1. **Schedule the console commands.**

   Run `sylius-paypal:settle-payments` periodically, for example every hour, and
   `sylius-paypal:prune-webhook-events` daily. See "`sylius-paypal:complete-payments` is renamed to
   `sylius-paypal:settle-payments` and settles authorized payments" and "PayPal webhook events are stored, so a
   duplicate delivery has one effect".

1. **Review your overrides of the plugin's templates.**

   The admin payment method pages, the create PayPal payment method modal and the shop payment page have changed,
   and some templates have moved or been removed. See "Templates" and "Removals".

## Behaviour changes

1. **The 2.x shop URLs of the PayPal checkout lead to the 3.0 checkout.**

   The 2.x payment page and its endpoints have been removed. A buyer may still be on them while the store is upgraded,
   and PayPal keeps sending a buyer back from the bank to the return URL of a PayPal order created by 2.x, so the
   following routes are kept with the 2.x URLs and parameters, and lead to the 3.0 checkout. They are deprecated and
   will be removed in 4.0. Except for the payment page redirect, they only settle, cancel or fail a `processing`
   payment whose PayPal order was not created by a `capture` or `authorize` Payment Request.

   The routes are now named `sylius_paypal_shop_pre_upgrade_*` (e.g. `sylius_paypal_shop_pre_upgrade_redirect_return`),
   and the 2.x route names are kept as deprecated aliases of them: generating a URL with a 2.x route name, e.g. from
   an overridden 2.x template, triggers a deprecation, while the requests to these URLs do not.

   | 2.x | 3.0 |
   |-----|-----|
   | `Sylius\PayPalPlugin\Controller\PayWithPayPalFormAction`, route `sylius_paypal_shop_pay_with_paypal_form` (`GET /pay-with-paypal/{orderToken}/{paymentId}`) | `Sylius\PayPalPlugin\Controller\PreUpgradeCheckoutController::payWithPayPalFormAction()` redirects to the payment page of the order (`sylius_shop_order_pay`) |
   | `Sylius\PayPalPlugin\Controller\CompletePayPalOrderAction`, route `sylius_paypal_shop_complete_paypal_order` (`POST /complete-pay-pal-order/{token}`) | `PreUpgradeCheckoutController::completePayPalOrderAction()` captures the approved PayPal order and returns the 2.x response, whose `return_url` is the order page, or the payment page of the order when the payment was not paid |
   | `Sylius\PayPalPlugin\Controller\CancelPayPalCheckoutPaymentAction`, route `sylius_paypal_shop_cancel_checkout_payment` (`POST /cancel-pay-pal-checkout-payment`) | `PreUpgradeCheckoutController::cancelCheckoutPaymentAction()` cancels the payment, so the order gets a new one; it leaves a payment whose payer is at the bank as it is |
   | `Sylius\PayPalPlugin\Controller\RedirectReturnAction`, route `sylius_paypal_shop_redirect_return` (`GET /paypal/redirect-return/{token}/{nonce}`) | `PreUpgradeCheckoutController::payerActionReturnAction()` settles the payment and redirects to the order page, or to the payment page of the order when the payment was cancelled or failed |
   | `Sylius\PayPalPlugin\Controller\RedirectCancelAction`, route `sylius_paypal_shop_redirect_cancel` (`GET /paypal/redirect-cancel/{token}/{nonce}`) | `PreUpgradeCheckoutController::payerActionCancelAction()` settles the payment; if it is still not paid, it fails it when the bank refused the payment (an `errorcode` other than `payment_error`) and cancels it otherwise, then redirects to the payment page of the order |

   The settlement of these payments is done by `Sylius\PayPalPlugin\Processor\PreUpgradePayPalOrderSettlementProcessor`,
   which decorates `sylius_paypal.processor.payment_settlement`. It locks the payment while settling it, completes
   only the orders 3.0 also treats as approved (PayPal completes the redirect payment sources itself; a card order
   waits until its 3D Secure authentication has a result; a payment created on 2.0 or 2.1, which stored no payment
   source, is judged by the payment source of its PayPal order), updates the
   amount and shipping address of the PayPal order first, verifies the 3D Secure result of the order before
   completing it (it cancels the payment when the authentication did not finish and fails it when the card was
   refused; the 2.x shop URLs then show the reason), fails the payment when PayPal declines the payment method of the
   buyer, and cancels the payment once it has not changed for 72 hours
   (`PreUpgradePayPalOrderSettlementProcessor::PAYPAL_ORDER_LIFETIME`, the longest an order stays valid at PayPal)
   when PayPal no longer returns its order, when the buyer never approved the order, or when PayPal refuses to update,
   capture or authorize an approved order. An approved order is still completed first, so a late payment is not lost.
   Before that, the error is reported, as it may come from a payment method pointing at the wrong PayPal environment.

   The routes point at `sylius_paypal.controller.pre_upgrade_checkout`; the services of the 2.x controllers
   (`sylius_paypal.controller.pay_with_paypal_form`, `sylius_paypal.controller.complete_paypal_order`,
   `sylius_paypal.controller.cancel_paypal_checkout_payment`, `sylius_paypal.controller.redirect_return` and
   `sylius_paypal.controller.redirect_cancel`) have been removed. The nonce of a return or cancel URL is checked by
   `PayPalPaymentDetails::matchesLegacyPayerActionReturnNonce()` and `matchesLegacyPayerActionCancelNonce()`;
   `PayerActionCheckerInterface::matchesPayerActionReturnNonce()` and `matchesPayerActionCancelNonce()`, and
   `Sylius\PayPalPlugin\Provider\NonceProvider` and its interface (`sylius_paypal.provider.nonce`), have been removed.

   The following 2.x endpoints have been removed without a route kept for the upgrade:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Controller\CreatePayPalOrderAction` (`sylius_paypal.controller.create_paypal_order`), route `sylius_paypal_shop_create_paypal_order` (`POST /create-pay-pal-order/{token}`) | `Sylius\PayPalPlugin\Controller\CreatePayPalOrderForPaymentRequestAction` (`sylius_paypal.controller.create_paypal_order_for_payment_request`), route `sylius_paypal_shop_create_paypal_order_for_payment_request` |
   | `Sylius\PayPalPlugin\Controller\CancelLastPayPalPaymentAction` (`sylius_paypal.controller.cancel_last_paypal_payment`), route `sylius_paypal_shop_cancel_last_payment` (`GET /order/{token}/cancel-last-pay-pal-payment`) | none |

1. **Express checkout from the cart and the product page captures through a Payment Request.**

   When the buyer approves in the wallet, `Sylius\PayPalPlugin\Controller\CompleteExpressCheckoutAction`
   (`sylius_paypal_shop_complete_express_checkout`, `POST /{_locale}/paypal/express-checkout/complete`) places the
   order with `Sylius\PayPalPlugin\Completer\ExpressCheckoutCompleter` and only then captures the PayPal order through
   a `capture` Payment Request, dispatched by `Sylius\PayPalPlugin\Dispatcher\ApprovedPayPalOrderPaymentRequestDispatcher`.
   The capture, its settlement and a declined or pending capture are handled as on the payment page. The response's
   `return_url` leads to the Payment Request (`/payment-request/pay/{hash}`), which ends on the thank-you page, or on
   the order to pay again when PayPal did not capture. A total that grew since the approval still returns the buyer
   to the unplaced checkout. A PayPal order created with the `AUTHORIZE` intent, by a payment method that authorizes
   (`use_authorize`), gets an `authorize` Payment Request instead, which leaves the payment `authorized`; the intent is
   stored in the payment details, so changing the capture strategy after the PayPal order was created does not matter.

   The request body (`orderId`, `payPalOrderId`) is unchanged; the response carries only `return_url`.

   The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Controller\ProcessPayPalOrderAction` (`sylius_paypal.controller.process_paypal_order`) | `Sylius\PayPalPlugin\Controller\CompleteExpressCheckoutAction` (`sylius_paypal.controller.complete_express_checkout`) |
   | route `sylius_paypal_shop_process_paypal_order` (`/process-pay-pal-order/`) | route `sylius_paypal_shop_complete_express_checkout` |
   | `Sylius\PayPalPlugin\Completer\PayPalExpressOrderCompleter` and its interface (`sylius_paypal.completer.express_order`) | `Sylius\PayPalPlugin\Completer\ExpressCheckoutCompleter` and its interface (`sylius_paypal.completer.express_checkout`) |
   | `processPayPalOrderUrl` in the context of `@SyliusPayPalPlugin/pay_from_cart_page.html.twig` and `@SyliusPayPalPlugin/pay_from_product_page.html.twig` | `completeExpressCheckoutUrl` |

1. **The PayPal buttons on the select payment step complete the checkout like the cart buttons.**

   The buttons rendered by `@SyliusPayPalPlugin/pay_from_payment_page.html.twig` create the PayPal order with
   `sylius_paypal_shop_create_paypal_order_from_cart` and complete the checkout with
   `sylius_paypal_shop_complete_express_checkout`, so the order is placed when the buyer approves and its PayPal order
   is captured through a `capture` Payment Request. Creating the PayPal order no longer selects the payment or moves
   the payment to `processing`, and closing the wallet only shows a flash message (`sylius_paypal_shop_cancel_order`).

   The context of `@SyliusPayPalPlugin/pay_from_payment_page.html.twig` has changed:

   | Removed | Replacement |
   |---|---|
   | `createPayPalOrderFromPaymentPageUrl` | `createPayPalOrderFromCartUrl` |
   | `completePayPalOrderFromPaymentPageUrl` | `completeExpressCheckoutUrl` |
   | `cancelPayPalPaymentUrl` | `path('sylius_paypal_shop_cancel_order')` in the template |

   The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Controller\CreatePayPalOrderFromPaymentPageAction` (`sylius_paypal.controller.create_paypal_order_from_payment_page`), route `sylius_paypal_shop_create_paypal_order_from_payment_page` (`/pay-pal-order-payment-page/{id}/create`) | `Sylius\PayPalPlugin\Controller\CreatePayPalOrderFromCartAction`, route `sylius_paypal_shop_create_paypal_order_from_cart` |
   | `Sylius\PayPalPlugin\Controller\CompletePayPalOrderFromPaymentPageAction` (`sylius_paypal.controller.complete_paypal_order_from_payment_page`), route `sylius_paypal_shop_complete_paypal_order_from_payment_page` (`/pay-pal-order-payment-page/{id}/complete`) | `Sylius\PayPalPlugin\Controller\CompleteExpressCheckoutAction`, route `sylius_paypal_shop_complete_express_checkout` |

1. **Completing the checkout no longer captures a PayPal payment.**

   Every PayPal order is now captured through a `capture` Payment Request after the order is placed, so nothing
   leaves a PayPal payment `processing` for checkout completion to capture. The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\EventListener\Workflow\CompletePayPalOrderListener` (`sylius_paypal.listener.workflow.complete_paypal_order`, on `workflow.sylius_order_checkout.completed.complete`) | none |
   | the `complete_paypal_order` callback of the `sylius_order_checkout` winzou state machine | none |
   | `Sylius\PayPalPlugin\Processor\PayPalOrderCompleteProcessor` (`sylius_paypal.processor.paypal_order_complete`) | `Sylius\PayPalPlugin\CommandHandler\CapturePayPalOrderPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Manager\PaymentStateManager` and its interface (`sylius_paypal.manager.payment_state`) | `Sylius\PayPalPlugin\CommandHandler\CapturePayPalOrderPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Processor\PayPalPaymentCompleteProcessor` and `Sylius\PayPalPlugin\Processor\PaymentCompleteProcessorInterface` (`sylius_paypal.processor.payment_complete`) | `Sylius\PayPalPlugin\Processor\PaymentCaptureProcessor` |
   | `Sylius\PayPalPlugin\Processor\OrderPaymentProcessor` (`sylius_paypal.order_processing.order_payment_processor.checkout`, decorating `sylius.order_processing.order_payment_processor.checkout`) | none, a cart no longer holds a `processing` PayPal payment |
   | `Sylius\PayPalPlugin\Controller\UpdatePayPalOrderAction` (`sylius_paypal.controller.update_paypal_order`), route `sylius_paypal_shop_update_paypal_order` (`/update-pay-pal-order`) | none, the shipping callback (`sylius_paypal_order_shipping_callback`) updates the PayPal order while the buyer is in the wallet |

   The `sylius_paypal.repository.query.pay_pal_payment.updatable_states` parameter is now `[cart]`: only the payment of
   an order that is not placed yet has its PayPal order updated.

1. **The buyer can no longer change the payment method of a `processing` payment.**

   The plugin no longer configures `sylius_core.checkout.payment.allowed_states`, which it used to extend with
   `processing`, so the Sylius default (`new` and `cart`) applies again, to every payment method of the store. It was added for the PayPal buttons on
   the select payment step, which no longer move the payment to `processing`. Since then it only let a buyer pay
   again for a payment still being processed, such as a PayPal payment whose capture is pending, which could charge
   them twice.

   The order page and the thank-you page offer the payment method change only when the order awaits payment and has
   a payment in one of the allowed states, through the new `sylius_paypal_can_change_payment_method(order)` Twig
   function (`Sylius\PayPalPlugin\Twig\ChangePaymentMethodExtension`). Otherwise the order page says that the payment
   method can no longer be changed, instead of showing a payment form with no payment to pay, and the buyer whose
   bank payment is still on its way keeps the link back to the bank.

   To let buyers change the payment method of a `processing` payment again, add the state back in your configuration;
   the order page and the thank-you page follow it:

   ```yaml
   sylius_core:
       checkout:
           payment:
               allowed_states: [new, cart, processing]
   ```

1. **A PayPal payment is refunded through a refund Payment Request.**

   The admin refunds a PayPal payment with the PayPal "Refund" button on the order page
   (`sylius_paypal_admin_order_payment_refund`, `PUT /admin/orders/{orderId}/payments/{id}/refund-paypal-payment`) or
   through the admin API (`PATCH /api/v2/admin/payments/{id}/paypal-refund`). Both create a `refund` Payment Request,
   or reuse the open one, and dispatch it with `RefundPayPalPaymentRequestDispatcherInterface`. The payment
   becomes `refunded` only once PayPal confirms the refund: `RefundPayPalPaymentRequestHandler` stores the
   confirmation in the payment details (`refunded`, `refund_id`) and applies the `refund` transition, a pending
   refund keeps the Payment Request `processing` until the `PAYMENT.CAPTURE.REFUNDED` webhook of that refund confirms
   it, and a refund PayPal rejects fails the Payment Request with the reason while the payment stays `completed`. A
   capture PayPal has already refunded is not refunded again: it is confirmed with the last completed refund of that
   capture listed in the PayPal order, whose id and status the Payment Request keeps as its response data.

   The late capture is refunded the same way, through a `refund_late_capture` Payment Request dispatched with
   `RefundPayPalLateCapturePaymentRequestDispatcherInterface`. `PayPalLateCaptureRefundConfirmationProcessorInterface`
   records the confirmed refund in the `paypal_late_capture` payment details and leaves the payment state alone, a
   pending refund keeps the Payment Request `processing` until the `PAYMENT.CAPTURE.REFUNDED` webhook of that refund
   confirms it:

   ```diff
    // Sylius\PayPalPlugin\Controller\RefundPayPalLateCaptureAction
    public function __construct(
        private PaymentRepositoryInterface $paymentRepository,
   -    private PaymentRefundProcessorInterface $lateCaptureRefundProcessor,
   +    private RefundPayPalLateCapturePaymentRequestDispatcherInterface $lateCaptureRefundPaymentRequestDispatcher,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private UrlGeneratorInterface $router,
    ) {
   ```

   The `refund` transition of a PayPal payment that PayPal has not confirmed as refunded is blocked by
   `PaymentRefundGuardListener` (on `workflow.sylius_payment.guard.refund`) or the `paypal_refund_confirmed` guard
   of the `sylius_payment` winzou state machine, so the core "Refund" button is hidden for such a payment and
   `PATCH /api/v2/admin/payments/{id}/refund` answers `422`. The listener has the priority `-100`, so it runs after
   the refund guards of other payment plugins, which may let the transition through with `setBlocked(false)` and
   would otherwise lift its block.

   The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\EventListener\Workflow\RefundPaymentListener` (`sylius_paypal.listener.workflow.refund_payment`, on `workflow.sylius_payment.transition.refund`) | `Sylius\PayPalPlugin\EventListener\Workflow\PaymentRefundGuardListener` (`sylius_paypal.listener.workflow.payment_refund_guard`) |
   | the `refund_paypal_order` callback of the `sylius_payment` winzou state machine | the `paypal_refund_confirmed` guard |
   | `Sylius\PayPalPlugin\Processor\PayPalPaymentRefundProcessor` (`sylius_paypal.processor.payment_refund`) | `Sylius\PayPalPlugin\CommandHandler\RefundPayPalPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Processor\UiPayPalPaymentRefundProcessor` (`sylius_paypal.processor.ui_paypal_payment_refund`) | `Sylius\PayPalPlugin\Controller\RefundPayPalPaymentAction` |
   | `Sylius\PayPalPlugin\Processor\PayPalLateCaptureRefundProcessor` (`sylius_paypal.processor.late_capture_refund`) | `Sylius\PayPalPlugin\CommandHandler\RefundPayPalLateCapturePaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Processor\PaymentRefundProcessorInterface` | none |
   | `Sylius\PayPalPlugin\Exception\PayPalOrderRefundException` | the reason of the failed refund Payment Request |

1. **PayPal is no longer promoted in the checkout.**

   The checkout lists and preselects the PayPal payment methods by their position, like any other payment method.
   The following have been removed without a replacement; give a PayPal payment method a lower position to show it
   first. A PayPal payment method created by the onboarding is placed at position 0.

   | Removed class / parameter | Removed service id |
   |---|---|
   | `Sylius\PayPalPlugin\Resolver\PayPalPrioritisingPaymentMethodsResolver` | `sylius_paypal.resolver.payment_method.paypal_prioritising` |
   | `Sylius\PayPalPlugin\Resolver\PayPalDefaultPaymentMethodResolver` | `sylius_paypal.resolver.payment_method.paypal` |
   | `sylius_paypal.prioritize_paypal_as_default_method` parameter | |
   | `sylius_paypal.prioritized_factory_name` parameter | |

1. **The PayPal payment method can only be created through the onboarding.**

   Opening the admin create form for the `sylius_paypal` gateway (`/admin/payment-methods/new/sylius_paypal`)
   now always redirects to the payment methods list. In 2.2 the form was blocked when a PayPal payment method
   already existed, and otherwise redirected to the facilitator onboarding in production and was usable in sandbox
   mode; now it is blocked in every case, and the admin is pointed to the onboarding with the
   `sylius_paypal.create_paypal_payment_method_via_onboarding` flash. Create the payment method with the production
   or sandbox onboarding available on the payment methods list instead of filling the credentials in by hand.

   A store can connect several PayPal accounts. Each onboarding creates a new PayPal payment method (`PAYPAL` named
   "PayPal", `PAYPAL_2` named "PayPal 2", ...) in the mode it was started in, with Pay Later and Pay Later messaging
   turned on, and Google Pay and Apple Pay turned on when the PayPal account has their capability active. Existing
   payment methods keep these toggles as they are.
   Apple Pay still needs the domains of the shop registered in PayPal's Apple Pay settings and the domain association
   file served, as listed in the "Prerequisites the plugin cannot handle for you" of `UPGRADE-2.2.md`: until then,
   Safari shows the button but fails the merchant validation. The `sylius_paypal.more_than_one_seller_not_allowed`
   flash message has been removed.

1. **`sylius-paypal:complete-payments` is renamed to `sylius-paypal:settle-payments` and settles authorized payments.**

   The former name stays as an alias. The command settles `authorized` PayPal payments as well as `processing` ones,
   loading them in batches (`--batch-size`, 100 by default). A payment it cannot settle is reported and the next ones
   are still settled; the command then exits with a failure. A capture made in the merchant's PayPal account emits no
   webhook event, and a void made there may not either, so run the command periodically, for example every hour, when
   you authorize payments:

   ```bash
   bin/console sylius-paypal:settle-payments
   ```

   `PAYMENT.AUTHORIZATION.CREATED` and `PAYMENT.AUTHORIZATION.VOIDED` join the webhook event types the plugin
   registers. Subscribe a webhook registered before with `bin/console sylius-paypal:register-webhook-event-types`.

   The command settles each payment through a `status` Payment Request, dispatched by the new
   `Sylius\PayPalPlugin\Dispatcher\StatusPaymentRequestDispatcherInterface`
   (`sylius_paypal.dispatcher.status_payment_request`), and reports the payments whose request failed with its
   reason. `StatusPaymentRequestHandler` reads a `processing` payment from PayPal, and an `authorized` one only when
   the payload of the Payment Request carries `settle_authorized: true`
   (`StatusPaymentRequestHandler::PAYLOAD_SETTLE_AUTHORIZED`), as the dispatcher sets it. The `status` Payment
   Request Sylius creates when the buyer comes back carries no payload, so a payment just authorized is not read from
   PayPal a second time. The constructor arguments deprecated in 2.2 have been removed, and the batch query, the
   dispatcher and the entity manager have been added:

   ```diff
    // Sylius\PayPalPlugin\Console\Command\CompletePaidPaymentsCommand
    public function __construct(
   -    private readonly PaymentRepositoryInterface $paymentRepository,
   -    private readonly ?ObjectManager $paymentManager = null,
   -    private readonly ?CacheAuthorizeClientApiInterface $authorizeClientApi = null,
   -    private readonly ?OrderDetailsApiInterface $orderDetailsApi = null,
   -    private readonly ?StateMachineInterface $stateMachine = null,
   -    private readonly ?PaymentSettlementProcessorInterface $paymentSettlementProcessor = null,
   +    private readonly PaypalPaymentBatchQueryInterface $paypalPaymentBatchQuery,
   +    private readonly StatusPaymentRequestDispatcherInterface $statusPaymentRequestDispatcher,
   +    private readonly EntityManagerInterface $entityManager,
    ) {
   ```

1. **The PayPal order of a payment is forgotten when the buyer chooses another payment method.**

   When the buyer switches from PayPal to another payment method, the details of a `cart` or `new` payment that
   still hold a PayPal order are cleared, so the payment no longer carries the abandoned PayPal order. It is done on
   the `select_payment` transition of `sylius_order_checkout`
   (`sylius_paypal.listener.workflow.remove_paypal_payment_details`, or the `paypal_remove_paypal_payment_details`
   winzou callback) and when an order is updated through the resource controller
   (`sylius_paypal.listener.remove_paypal_payment_details`, on `sylius.order.pre_update`), both through
   `sylius_paypal.remover.payment_details`.

## New features and configuration

### Several PayPal accounts and modes

1. **The mode of a PayPal payment method is stored in its gateway config and set by the onboarding.**

   Each PayPal payment method keeps its mode under the `sandbox` key of its gateway config. The onboarding sets it,
   and the payment method form shows it as a "Sandbox mode" or "Production mode" badge next to the PayPal account
   status. A store that uses both modes has a PayPal payment method for each, with its own credentials.

   The `Version20261104120000` (MySQL) and `Version20261104120001` (PostgreSQL) migrations store the mode of 2.x in
   every PayPal gateway config without the `sandbox` key: the `sylius_paypal.sandbox` configuration option, `true`
   by default and overridden by the `SYLIUS_PAYPAL_SANDBOX_ENABLED` environment variable. Keep the option or the
   variable as it was in 2.x until the migrations have run. The option is deprecated, is read only by these
   migrations and will be removed in 4.0. Run the migrations through the console of the application, so the mode
   can be read; when it cannot, they stop instead of guessing it.

   A gateway config Sylius has already encrypted cannot be changed by the migrations, so they log a warning about it
   and leave it without the `sandbox` key, so it is used in production. If it is a sandbox account, connect it
   again through the onboarding, which creates a new PayPal payment method, and disable this one. Do not add the
   `sandbox` key to it in the database: Sylius cannot decrypt a config with a plain value in it.

   The following parameters and services have been removed:

   | Removed | Replacement |
   |---|---|
   | `sylius_paypal.sandbox` parameter | the `sandbox` key of the gateway config of each PayPal payment method (`PayPalGatewayConfig::isSandbox()`) |
   | `sylius_paypal.api_base_url` parameter | `Sylius\PayPalPlugin\Provider\HostProviderInterface::getApiBaseUrlForMode()` (`sylius_paypal.provider.host`) |
   | `sylius_paypal.web_url` parameter | `Sylius\PayPalPlugin\Provider\HostProviderInterface::getWebUrlForMode()` (`sylius_paypal.provider.host`) |

   The following constructor signatures have changed:

   ```diff
    // Sylius\PayPalPlugin\Provider\WebhookIdProvider
    public function __construct(
        private GenericApiInterface $genericApi,
   -    private CacheAuthorizeClientApiInterface $authorizeClientApi,
   -    private UrlGeneratorInterface $urlGenerator,
   -    private string $baseUrl,
   -    private string $webhookBaseUrl = '',
   -    ?WebhookUrlProviderInterface $webhookUrlProvider = null,
   +    private HostProviderInterface $hostProvider,
   +    private WebhookUrlProviderInterface $webhookUrlProvider,
    ) {
   ```

   ```diff
    // Sylius\PayPalPlugin\Twig\PayPalExtension
    public function __construct(
   -    private readonly bool $sandbox,
        // ...
   +    private readonly HostProviderInterface $hostProvider,
    ) {
   ```

   The PayPal client, `AuthorizeClientApi`, `WebhookApi` and `WebhookSignatureVerifier` take the mode from the
   payment method they are called for, as described below.

1. **The storefront takes the PayPal account of the channel or of the payment being paid.**

   The buttons on the product and cart pages, their Pay Later messages and express checkout use the first enabled
   PayPal payment method of the channel by position (`PayPalPaymentMethodsResolverInterface::getInChannel()`); express
   checkout moves a cart paid with another PayPal payment method to it. The buttons and Pay Later messages on the select
   payment page use the PayPal payment method they are shown for: `renderPaymentPageButtonsAction` takes its code as the
   `paymentMethodCode` attribute and passes it to `sylius_paypal_shop_create_paypal_order_from_cart` as the
   `paymentMethod` query parameter (answered with `400` when it is not a PayPal payment method of the order's channel),
   and `sylius_paypal_is_messaging_enabled()`, `sylius_paypal_web_sdk_script_url()` and
   `sylius_paypal_web_sdk_instance_config()` accept an optional payment method. The payment page takes the client id,
   partner attribution id, mode and the enabled payment sources from the payment method of the Payment Request being
   paid.

   The PayPal Web SDK can be loaded from one host per page only, so on a page that shows PayPal payment methods of
   both modes, the buttons and Pay Later messages of the methods of the mode loaded second are not rendered.

   ```diff
    // Sylius\PayPalPlugin\Provider\WebSdkConfigurationProviderInterface
   -public function getScriptUrl(): string;
   +public function getScriptUrl(PaymentMethodInterface $paymentMethod): string;
    public function getInstanceConfig(
   -    ChannelInterface $channel,
   +    PaymentMethodInterface $paymentMethod,
        string $pageType,
        array $components = self::DEFAULT_COMPONENTS,
        ?string $locale = null,
    ): array;
   ```

   ```diff
    // Sylius\PayPalPlugin\Provider\PayPalPaymentPageContextProviderInterface
   -public function provide(PaymentInterface $payment, string $locale): array;
   +public function provide(PaymentRequestInterface $paymentRequest, string $locale): array;
   ```

   The payment page context also carries `sandbox`, `messagingEnabled` and `messagingInstanceConfig`; the
   `sylius_is_paypal_sandbox()` Twig function has been removed, use `context.sandbox` on the payment page.

   The payment page context no longer carries `completePayPalOrderUrl` and `cancelPayPalPaymentUrl`, and its
   `createPayPalOrderUrl` leads to `sylius_paypal_shop_create_paypal_order_for_payment_request`. Once the buyer
   approves or cancels, the payment page goes to the return or cancel URL of the PayPal order instead, so the
   `completeOrderUrl` and `cancelOrderUrl` values of the `@sylius/paypal-plugin/paypal-payment-wallet-button` and
   `@sylius/paypal-plugin/paypal-payment-card-fields` Stimulus controllers, and the `completeOrderUrl` value of
   `@sylius/paypal-plugin/paypal-payment-apple-pay` and `@sylius/paypal-plugin/paypal-payment-google-pay`, have been
   removed.

   The following constructor signatures have changed:

   | Class | Change |
   |---|---|
   | `Sylius\PayPalPlugin\Provider\WebSdkConfigurationProvider` | takes only `HostProviderInterface` and the test buyer country |
   | `Sylius\PayPalPlugin\Provider\PayPalPaymentPageContextProvider` | takes only `PaymentSdkConfigurationProviderInterface` and `UrlGeneratorInterface`; its component and page type constants moved to `PaymentSdkConfigurationProvider` |
   | `Sylius\PayPalPlugin\Provider\EligibleRedirectPaymentSourcesProvider` | lost `PayPalFundingSourcesConfigurationProviderInterface` |
   | `Sylius\PayPalPlugin\Controller\PayPalButtonsController` | lost `PayPalConfigurationProviderInterface`, `PayPalFundingSourcesConfigurationProviderInterface`, `LocaleContextInterface` and `LocaleProcessorInterface`; requires `PayPalPaymentMethodsResolverInterface`, `WebSdkConfigurationProviderInterface` and `CurrentPayPalLocaleProviderInterface`, and reads the configuration from the resolved payment method |
   | `Sylius\PayPalPlugin\Twig\PayPalExtension` | requires `PayPalPaymentMethodsResolverInterface` as its first argument, then `ChannelContextInterface`, `WebSdkConfigurationProviderInterface`, `PayerActionCheckerInterface` and `CurrentPayPalLocaleProviderInterface`; lost `PayPalFundingSourcesConfigurationProviderInterface` |
   | `Sylius\PayPalPlugin\Controller\CreatePayPalOrderFromCartAction` | lost `PayPalFundingSourcesConfigurationProviderInterface` and `ExpressCheckoutCheckerInterface`; requires `OrderPaymentsRemoverInterface`, `OrderProcessorInterface`, `PayPalPaymentMethodsResolverInterface` and `OrderOwnershipVerifierInterface`; Venmo is checked on the PayPal payment method of the order |
   | `Sylius\PayPalPlugin\Controller\AddToCartAction` | requires `CartStorageInterface` and `PayPalPaymentMethodsResolverInterface` instead of `PayPalFundingSourcesConfigurationProviderInterface`; lost `ExpressCheckoutCheckerInterface`; Venmo is checked on the PayPal payment method of the channel |

   `Sylius\PayPalPlugin\Provider\PayPalConfigurationProvider` (`sylius_paypal.provider.paypal_configuration`),
   `Sylius\PayPalPlugin\Provider\PayPalConfigurationProviderInterface` and
   `Sylius\PayPalPlugin\Provider\PayPalFundingSourcesConfigurationProviderInterface` have been removed; read the
   configuration of the payment method returned by `PayPalPaymentMethodsResolverInterface::getInChannel()` instead.

   `Sylius\PayPalPlugin\Checker\ExpressCheckoutChecker` and
   `Sylius\PayPalPlugin\Checker\ExpressCheckoutCheckerInterface` (`sylius_paypal.checker.express_checkout`) have been
   removed; express checkout reads `express_checkout_enabled` from the gateway config of the PayPal payment method.

### Authorize and capture

1. **The PayPal payment method can authorize payments and capture them later.**

   The new "Capture strategy" setting of the PayPal payment method (Immediate capture, or Authorize and capture)
   stores `use_authorize` in its gateway config:

   | `use_authorize` | Sent to PayPal | Payment after the buyer approves |
   |---|---|---|
   | `false` (default) | `"intent": "CAPTURE"`, then `POST /v2/checkout/orders/{id}/capture` | `completed` |
   | `true` | `"intent": "AUTHORIZE"`, then `POST /v2/checkout/orders/{id}/authorize` | `authorized` |

   `PayPalOrderFactory` sends the `AUTHORIZE` intent when `PaymentAuthorizationCheckerInterface`, its new last
   constructor argument, allows the payment source (see "Constructor arguments that were optional in 2.2 are
   required").

   Like the capture, `AuthorizePayPalOrderPaymentRequestHandler` locks the Payment and then the Payment Request
   (`PESSIMISTIC_WRITE`) before reading its state, so the buyer's return and the `CHECKOUT.ORDER.APPROVED` webhook
   authorizing it at the same time handle it one after the other.

   Sylius picks the `authorize` Payment Request action from the same key, on the order pay page, in express
   checkout and in the shop API. An authorizing payment method offers only the payment sources listed in
   `sylius_paypal.authorize.payment_sources` (PayPal with Pay Later, Venmo, cards, Apple Pay and Google Pay by
   default); redirect methods such as Trustly are hidden. The list accepts only these sources, so it can narrow the
   default but not extend it:

   ```yaml
   sylius_paypal:
       authorize:
           payment_sources: [paypal, venmo, card, apple_pay, google_pay]
   ```

   In 2.x `use_authorize` was a hidden, always `true` flag that made Payum postpone creating the PayPal order; it
   never meant a PayPal authorization. The migrations (see [Required actions](#required-actions)) set
   it to `false` on the PayPal gateway configs saved by 2.x, so they keep capturing.

1. **A payment method that authorizes offers only the payment sources PayPal can authorize.**

   `Sylius\PayPalPlugin\Checker\PaymentAuthorizationCheckerInterface` (`sylius_paypal.checker.payment_authorization`)
   tells whether a payment source is allowed by the payment method's capture strategy. The payment page hides the
   others, and the `cardEnabled` variable tells the card fields template whether to render.

   ```diff
    // Sylius\PayPalPlugin\Provider\EligibleRedirectPaymentSourcesProvider
    public function __construct(
   -    private CacheAuthorizeClientApiInterface $authorizeClientApi,
        private FindEligibleMethodsApiInterface $findEligibleMethodsApi,
   -    private PayPalFundingSourcesConfigurationProviderInterface $fundingSourcesConfigurationProvider,
        private LoggerInterface $logger,
   +    private PaymentAuthorizationCheckerInterface $paymentAuthorizationChecker,
    ) {
   ```

1. **An authorized PayPal payment is captured, voided and settled through Payment Requests, webhooks and a command.**

   ```mermaid
   stateDiagram-v2
       processing --> authorized: PayPal creates the authorization
       authorized --> completed: capture_authorization request, the capture is COMPLETED
       authorized --> cancelled: order cancelled, then a void_authorization request
       authorized --> cancelled: authorization VOIDED or EXPIRED at PayPal
       processing --> failed: authorization DENIED
       authorized --> failed: authorization DENIED
   ```

   An authorized payment moves on from three places: a Payment Request the shop dispatches, a webhook, or the
   `sylius-paypal:settle-payments` command, which picks up what PayPal does not report.

   The default of the `sylius_paypal.repository.query.pay_pal_payment.settleable_states` parameter, the payment states
   a webhook may settle, gains `authorized`, and `new`, as a PayPal payment stays `new` until its PayPal order is
   captured.

1. **An authorized PayPal payment is captured from the admin panel through a Payment Request.**

   The "Complete" button of an authorized PayPal payment and `PATCH /api/v2/admin/payments/{id}/paypal-capture`
   dispatch a `capture_authorization` Payment Request. The payment is completed once PayPal reports the capture as
   completed, right away or through the `PAYMENT.CAPTURE.COMPLETED` webhook; a rejected capture fails the request and
   keeps the payment authorized. Until then the core `complete` transition is guarded by `PaymentCompleteGuardListener`
   (on `workflow.sylius_payment.guard.complete`), so the core "Complete" button is hidden and
   `PATCH /api/v2/admin/payments/{id}/complete` answers `422`. The listener has the priority `-100`, so it runs after
   the complete guards of other payment plugins, which may let the transition through with `setBlocked(false)` and
   would otherwise lift its block.

   | Service | Role |
   |---|---|
   | `sylius_paypal.controller.capture_authorization` (routes `sylius_paypal_admin_order_payment_capture_authorization`, `PUT /admin/orders/{orderId}/payments/{id}/capture-paypal-authorization`, and `sylius_paypal_admin_payment_capture_authorization`, `PUT /admin/payments/{id}/capture-paypal-authorization`) | the admin panel buttons on the order page and on the payment list |
   | `sylius_paypal.applicator.payment_capture` | the admin API operation |
   | `sylius_paypal.dispatcher.capture_authorization_payment_request` | dispatches the Payment Request |
   | `sylius_paypal.completer.capture_authorization_payment_request` | completes the request once a pending capture completes |
   | `sylius_paypal.checker.payment_completion` | guards the `complete` transition |

   On the payment list, the `complete` item action of the `sylius_admin_payment` grid now has the `complete_payment`
   type (`@SyliusPayPalPlugin/admin/payment/grid/action/complete_payment.html.twig`), which sends an authorized PayPal
   payment to the capture route and renders the core transition button for any other payment. With the winzou state
   machine, the `sylius_payment` graph gets the `paypal_capture_confirmed` guard on `complete` and the
   `paypal_complete_capture_authorization_payment_requests` (after `complete` from `authorized`) and
   `paypal_void_cancelled_authorization` (after `cancel` from `authorized`) callbacks.

   The `capture_authorization` and `void_authorization` actions are for the admin only, so keep them out of
   `sylius_api.shop_payment_request.allowed_actions`.

1. **The authorization of a cancelled PayPal payment is voided through a Payment Request.**

   Cancelling an authorized PayPal payment, usually by cancelling its order, dispatches a `void_authorization` Payment
   Request (`sylius_paypal.listener.workflow.void_cancelled_authorization`,
   `sylius_paypal.dispatcher.void_authorization_payment_request`). The cancellation does not wait for PayPal: a void
   PayPal rejects fails the request with the reason, and the funds stay held until the authorization expires. When
   PayPal cannot be reached, the request stays processing; with an asynchronous `payment_request` transport Messenger
   retries it and finally keeps it in `payment_request_failed`, from where it is retried with:

   ```bash
   bin/console messenger:failed:retry --transport=payment_request_failed
   ```

   When a payment is cancelled while its order is not, for example after a void made at PayPal, Sylius moves the
   order's `payment_state` back to `awaiting_payment`.

### Webhooks

1. **PayPal webhooks are accepted on `/payment-methods/{code}`.**

   Sylius' `sylius_payment_method_notify` route accepts PayPal webhooks for the payment method in the URL.
   `sylius_paypal.provider.notify_payment` verifies the signature with that method's webhook and finds the
   payment by the Payment Request hash PayPal was given as `custom_id`, then by the PayPal order or capture id.
   A signature it cannot verify is answered `404`, an event about no payment of that method `204`.
   `NotifyPaymentRequestHandler` changes nothing for an event it has already received, reads the event's
   resource again from PayPal and hands it to the `Sylius\PayPalPlugin\Processor\Webhook\WebhookEventProcessorInterface`
   tagged `sylius_paypal.webhook_event_processor` with that `event_type`; an event without one is recorded as
   `ignored`. The merchant events PayPal sends to this endpoint:

   | Event | Effect |
   |---|---|
   | `PAYMENT.CAPTURE.COMPLETED`, `.DENIED`, `.DECLINED`, `.PENDING` | settles the payment from its capture, an authorized payment too once its authorization has been captured, from the admin panel or at PayPal |
   | `PAYMENT.CAPTURE.REFUNDED` | refunds the payment, or marks its `paypal_late_capture` refunded, and completes the refund Payment Request waiting for that refund |
   | `PAYMENT.CAPTURE.REVERSED` | refunds the payment, or marks its `paypal_late_capture` refunded, without completing a refund Payment Request still waiting for PayPal |
   | `CHECKOUT.ORDER.APPROVED` | captures, or authorizes when the payment method authorizes, the order of a payment request still awaiting it; a capture or an authorization PayPal refuses stays on the failed payment request with its reason |
   | `CHECKOUT.ORDER.PROCESSED`, `CHECKOUT.ORDER.COMPLETED` | ignored; the capture events settle the payment |
   | `PAYMENT.AUTHORIZATION.CREATED` | authorizes the payment whose authorization PayPal created, when the payer never came back to the shop |
   | `PAYMENT.AUTHORIZATION.VOIDED` | cancels the authorized payment whose authorization was voided outside the shop, without voiding it again |
   | `VAULT.PAYMENT-TOKEN.CREATED`, `VAULT.PAYMENT-TOKEN.DELETED` | ignored and answered `204`; the webhook is subscribed to them for the vaulting handled from 3.1 |

   ```diff
    // Sylius\PayPalPlugin\Verifier\WebhookRequestVerifierInterface
   -public function verify(Request $request): bool;
   +public function verify(Request $request, PaymentMethodInterface $paymentMethod): bool;
   ```

   `SettleablePaypalPaymentQueryInterface` has gained `getForSettlementByCaptureId(): PaymentInterface` and
   `getByPaymentRequestHash(): PaymentInterface`. `WebhookEventPaymentResolver` finds the payment of the Payment Request
   an event names through the latter, without loading the Payment Request, so the webhook does not rewrite (and lock)
   the Payment Request a buyer may be capturing at the same time.

1. **PayPal webhooks are registered on the `/payment-methods/{code}` endpoint of their payment method.**

   The onboarding, the payment method enabler and `sylius-paypal:register-webhook-event-types` register the webhook
   of a PayPal payment method on its `sylius_payment_method_notify` URL instead of `/paypal-webhook/api/`, subscribed
   to `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.DECLINED`,
   `PAYMENT.CAPTURE.PENDING`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`, `PAYMENT.AUTHORIZATION.CREATED`,
   `PAYMENT.AUTHORIZATION.VOIDED`, `VAULT.PAYMENT-TOKEN.CREATED` and `VAULT.PAYMENT-TOKEN.DELETED`.

   `/paypal-webhook/api/` no longer exists, so a webhook still registered on it has to be moved:

   1. Make the console generate the public URL of the shop: set `SYLIUS_PAYPAL_WEBHOOK_BASE_URL`
      (`sylius_paypal.webhook_base_url`) or give the channels of the PayPal payment method their hostname. Without
      either, the command builds the URL from the console request context (`framework.router.default_uri`,
      `localhost` by default), which PayPal rejects.
   2. Run `bin/console sylius-paypal:register-webhook-event-types` as part of the deployment, right when the new
      release goes live; with an atomic deployment, from the new release before switching to it. For every PayPal
      payment method it finds the webhook registered on its notify URL or on `/paypal-webhook/api/`, points it at
      `/payment-methods/{code}` through a PATCH, so its id stays the same, subscribes it to the events above and
      stores its id. It registers a new webhook only when it finds none, and leaves a webhook already pointing at
      `/payment-methods/{code}` with all these events as it is, so it can be run again.
   3. Check that it reports `Updated webhook <id> of "<code>" to point at <url>.` (or `Registered webhook <id> of
      "<code>" at <url>.` for a new one, or `Webhook <id> of "<code>" is already up to date at <url>.`) with the
      public URL of the shop for every PayPal payment method and exits with `0`. A webhook it could not update stays
      where it was: fix the URL and run it again.

   Run the command again on the deployment of every release that adds event types. The edit page of a PayPal payment
   method flags a webhook whose state is unknown, that misses event types or points elsewhere, and updates it with the
   same registrar as the command. The registrar keeps a webhook on the notify URL it is registered on, whichever host of
   `WebhookUrlProviderInterface::isNotifyUrl()` that is, and points only a webhook on the legacy path or another host
   at the URL `provide()` gives. It reads the webhook from PayPal first and sends no PATCH for one already on a notify
   URL with all the event types above: it only stores its URL and event types, so "Update webhook" on a payment
   method onboarded on 2.x whose webhook is up to date changes nothing at PayPal.

   `SellerWebhookEventTypesRegistrarInterface::register()` returns the `Sylius\PayPalPlugin\Model\WebhookRegistration`
   it made, created through `WebhookRegistration::registered()`, `updated()` or `upToDate()`: the webhook id, its URL and
   whether it was registered anew (`isNew()`) or was already up to date (`isUpToDate()`).

   Until the command runs, PayPal gets a `404` from `/paypal-webhook/api/` for every event. A webhook moved before
   the new release is live gets an error from `/payment-methods/{code}` until it is, as the old release has no PayPal
   notify payment provider. PayPal delivers a failed event again for up to 3 days, so nothing is lost when the
   deployment and the command happen close together; a webhook left on `/paypal-webhook/api/` keeps failing and
   PayPal may disable it.

   Payment methods that share PayPal credentials used to share one webhook: the first of them takes it over and the
   others get their own. PayPal sends every event to each of them, and a payment method answers `204` to an event
   about a payment of another one.

   `WebhookUrlProviderInterface::LEGACY_PATH` is only there for the command to find a webhook still registered on
   `/paypal-webhook/api/`; it will be removed in 4.0.

   The webhook URL starts with `sylius_paypal.webhook_base_url`, which the plugin reads from the
   `SYLIUS_PAYPAL_WEBHOOK_BASE_URL` environment variable. When it is empty, the URL takes the host of the
   request, and on the console the hostname of the first enabled channel of the payment method that has one other
   than `localhost`, so the command does not register `localhost`; only without such a channel does the console fall
   back to the request context (`framework.router.default_uri`). `WebhookUrlProvider` takes the `request_stack` for
   that. It always gives an `https` URL, switching an `http` base URL or request context to `https`;
   `WebhookApi::register()` and `UpdateWebhookApi::update()` send the URL they are given as it is.

   `WebhookIdProvider` looks the webhook up by the notify URL on every host it may have been registered on and only then
   by `/paypal-webhook/api/` on them (`WebhookUrlProviderInterface::provideCandidates()`): the configured base URL, the
   request host and the hostnames of the enabled channels of the payment method, so a webhook registered on the admin
   host or on another channel is found and moved instead of a second one being registered.
   It is the `sylius_paypal.provider.webhook_id.lookup` service; `sylius_paypal.provider.webhook_id` is the
   `PersistingWebhookIdProvider` wrapping it instead of decorating it, so the `sylius_paypal.provider.webhook_id.persisting`
   service has been removed.
   `SellerWebhookEventTypesRegistrar` gets it from `sylius_paypal.provider.webhook_id.lookup`, which asks PayPal
   every time, so the refresh cooldown of `sylius_paypal.provider.webhook_id` cannot make it register a second webhook,
   and stores the id of the webhook it updates or registers in the gateway config through
   `Sylius\PayPalPlugin\Updater\WebhookIdUpdaterInterface` (`sylius_paypal.updater.webhook_id`), which
   `PersistingWebhookIdProvider` now takes instead of the object manager. `updateRegistered()` stores the id and the
   URL of the `WebhookRegistration` together with `WebhookEventTypes::HANDLED` (the `webhook_url` and
   `webhook_event_types` keys, read through `PayPalGatewayConfig::webhookUrl()` and `webhookEventTypes()`). For a
   webhook it leaves as it is, or when PayPal answers the update with `WEBHOOK_PATCH_REQUEST_NO_CHANGE`, the registrar
   stores them as well and returns a registration whose `WebhookRegistration::isUpToDate()` is `true`.
   `PersistingWebhookIdProvider` stores only the id of a webhook it looks up through `update()`, which leaves the
   gateway config as it is when the id has not changed and otherwise removes the URL and the event types stored
   before, as they belong to another webhook:

   ```php
    // Sylius\PayPalPlugin\Updater\WebhookIdUpdaterInterface
    public function update(PaymentMethodInterface $paymentMethod, string $webhookId): void;
    public function updateRegistered(PaymentMethodInterface $paymentMethod, WebhookRegistration $registration): void;
   ```

   `SellerWebhookEventTypesRegistrar` reads the webhook from PayPal before updating it:

   ```diff
    // Sylius\PayPalPlugin\Registrar\SellerWebhookEventTypesRegistrar
    public function __construct(
        private WebhookIdProviderInterface $webhookIdProvider,
   -    private CacheAuthorizeClientApiInterface $authorizeClientApi,
        private UpdateWebhookApiInterface $updateWebhookApi,
        private WebhookApiInterface $webhookApi,
   +    private GenericApiInterface $genericApi,
   +    private HostProviderInterface $hostProvider,
        private WebhookUrlProviderInterface $webhookUrlProvider,
   +    private WebhookIdUpdaterInterface $webhookIdUpdater,
    ) {
   ```

   The onboarding stores the id, the URL and the event types of the webhook it registers the same way:

   ```diff
    // Sylius\PayPalPlugin\Registrar\SellerWebhookRegistrar
    public function __construct(
   -    private AuthorizeClientApiInterface $authorizeClientApi,
   -    private UrlGeneratorInterface $urlGenerator,
        private WebhookApiInterface $webhookApi,
   -    ?WebhookUrlProviderInterface $webhookUrlProvider = null,
   +    private WebhookUrlProviderInterface $webhookUrlProvider,
   +    private WebhookIdUpdaterInterface $webhookIdUpdater,
    ) {
   ```

   ```diff
    // Sylius\PayPalPlugin\Provider\WebhookUrlProviderInterface
   -public const ROUTE = 'sylius_paypal_webhook_refund_order';
   +public const ROUTE = 'sylius_payment_method_notify';
   +public const LEGACY_PATH = '/paypal-webhook/api/';

   -public function provide(): string;
   +public function provide(PaymentMethodInterface $paymentMethod): string;
   +/** @return list<string> */
   +public function provideCandidates(PaymentMethodInterface $paymentMethod): array;
   +public function isNotifyUrl(PaymentMethodInterface $paymentMethod, string $url): bool;
   ```

   ```diff
    // Sylius\PayPalPlugin\Api\UpdateWebhookApiInterface
   -public function updateEventTypes(string $token, string $webhookId, array $eventTypes): array;
   +public function update(PaymentMethodInterface $paymentMethod, string $webhookId, string $webhookUrl, WebhookEventTypes $eventTypes): array;
   ```

   The event types the plugin subscribes a webhook to are `Sylius\PayPalPlugin\Model\WebhookEventTypes::HANDLED`
   instead of `WebhookApi::EVENT_TYPES`. `WebhookEventTypes` also reads the event types stored in the gateway config
   (`PayPalGatewayConfig::webhookEventTypes()`) or returned by PayPal (`fromPayPal()`), tells which of the handled ones
   they miss (`missing()`) and gives them in the shape PayPal expects (`toPayPal()`).

   The `sylius_paypal_webhook_refund_order` route (`/paypal-webhook/api/`), its `@SyliusPayPalPlugin/config/routes/webhook.yaml`
   resource and the following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Controller\Webhook\PayPalWebhookAction` (`sylius_paypal.controller.webhook.paypal_webhook`) | `Sylius\PayPalPlugin\Controller\Webhook\PaymentMethodNotifyAction` |
   | `Sylius\PayPalPlugin\Controller\Webhook\RefundOrderAction` (`sylius_paypal.controller.webhook.refund_order`) | `Sylius\PayPalPlugin\Controller\Webhook\PaymentMethodNotifyAction` |
   | `Sylius\PayPalPlugin\Processor\Webhook\RefundOrderWebhookProcessor` (`sylius_paypal.processor.webhook.refund_order`) | `Sylius\PayPalPlugin\Processor\Webhook\RefundPaymentWebhookEventProcessor` |
   | `Sylius\PayPalPlugin\Processor\Webhook\CapturePaymentWebhookProcessor` (`sylius_paypal.processor.webhook.capture_payment`) | `Sylius\PayPalPlugin\Processor\Webhook\SettlePaymentWebhookEventProcessor` |
   | `Sylius\PayPalPlugin\Processor\Webhook\WebhookProcessorInterface` | `Sylius\PayPalPlugin\Processor\Webhook\WebhookEventProcessorInterface` |
   | `Sylius\PayPalPlugin\Provider\PayPalRefundDataProvider` and its interface (`sylius_paypal.provider.paypal_refund_data`) | the event resource `NotifyPaymentRequestHandler` reads again from PayPal |
   | `PaypalPaymentQueryInterface::getForRefundingByOrderId()` and the `sylius_paypal.repository.query.pay_pal_payment.refundable_states` parameter | none |

   The following constructor signature has changed:

   ```diff
    // Sylius\PayPalPlugin\Repository\Query\PaypalPaymentQuery
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PaymentRepositoryInterface&EntityRepository $paymentRepository,
        private array $updatableStates = [...],
        private array $cancellableStates = [...],
   -    private array $refundableStates = [PaymentInterface::STATE_COMPLETED],
        private array $settleableStates = [...],
    ) {
   ```

   `WebhookRequestVerifier` no longer depends on `PayPalPaymentMethodProviderInterface`.

1. **Removing a PayPal payment method unregisters its webhook.**

   Once a PayPal payment method is removed in the admin panel (`sylius.payment_method.post_delete`) or through the
   admin API (`sylius_paypal.state_processor.unregister_webhook_remove` decorates
   `api_platform.doctrine.orm.state.remove_processor`), `sylius_paypal.registrar.seller_webhook_unregisterer` deletes
   the webhook stored as its `webhook_id` at PayPal, so connecting the same account again does not leave a second
   webhook on the same URL. A payment method that could not be removed, as one with payments, keeps its webhook, and
   so does a webhook another PayPal payment method still stores, as the one found on the legacy `/paypal-webhook/api/`
   URL. A webhook is unregistered only when its URL, the stored `webhook_url` or, when none is stored, the one PayPal
   returns for the webhook, is the notify or the legacy URL of the payment method on the configured webhook base URL
   or on the host of the request (`WebhookUrlProviderInterface::isOwnUrl()`; the hostnames of the channels do not
   count). So removing the payment method on a staging copy of the production database does not delete the production
   webhook, as long as the staging environment does not keep the production `SYLIUS_PAYPAL_WEBHOOK_BASE_URL` either.
   A webhook on another URL is kept and logged as a warning: when the admin panel or the admin API of the shop runs
   on another host than the one the webhook was registered on, set `SYLIUS_PAYPAL_WEBHOOK_BASE_URL`
   (`sylius_paypal.webhook_base_url`) so the webhook is still taken as the shop's own. A webhook PayPal no longer has
   is taken as unregistered, and any other PayPal API error is logged without stopping the removal.

   Code of your own that removes PayPal payment methods in another way calls the unregisterer once the removal is
   committed:

   ```php
   $sellerWebhookUnregisterer->unregister($paymentMethod);
   ```

   Outside of a request, as in a console command or a Messenger handler, the host of the request is the one of the
   router context (`framework.router.default_uri`, `localhost` by default), so set `SYLIUS_PAYPAL_WEBHOOK_BASE_URL`
   or `framework.router.default_uri` there, or the webhook is kept.

   ```diff
    interface WebhookApiInterface
    {
        public function register(PaymentMethodInterface $paymentMethod, string $webhookUrl): array;
   +
   +    public function unregister(PaymentMethodInterface $paymentMethod, string $webhookId): void;
    }
   ```

   ```diff
    interface WebhookUrlProviderInterface
    {
        public function isNotifyUrl(PaymentMethodInterface $paymentMethod, string $url): bool;
   +
   +    public function isOwnUrl(PaymentMethodInterface $paymentMethod, string $url): bool;
    }
   ```

1. **PayPal webhook events are stored, so a duplicate delivery has one effect.**

   The `Version20261015120000` (MySQL) and `Version20261015120001` (PostgreSQL) migrations, run in the "Run the
   migrations" required action, add the `sylius_paypal_plugin_webhook_event` table. It keeps the id of each received webhook event per payment method for
   `sylius_paypal.webhook_event_retention_days` days (`30` by default). Schedule
   `bin/console sylius-paypal:prune-webhook-events [--days=30]` to remove older ones.

1. **The admin shows the state of the webhook of a PayPal payment method from its gateway config.**

   The payment method list flags a PayPal payment method whose webhook needs an update with a badge next to its name,
   and its edit page explains why in an alert above its configuration. Neither asks PayPal:
   `Sylius\PayPalPlugin\Checker\WebhookStateCheckerInterface` (`sylius_paypal.checker.webhook_state`) compares the
   URL and the event types stored with the webhook (see above) with the notify URL of the payment method and the
   event types the plugin handles (`WebhookEventTypes::HANDLED`). It returns a `Sylius\PayPalPlugin\Model\WebhookState`:

   - up to date (`isUpToDate()`): nothing is shown,
   - out of date: the webhook points elsewhere (`pointsElsewhere()`, `registeredUrl()`) or misses event types
     (`missingEventTypes()`),
   - unknown (`isKnown()` is `false`): the gateway config has no URL or event types stored, as for a payment method
     onboarded on 2.x.

   Run `bin/console sylius-paypal:register-webhook-event-types` to update the webhook and store its URL and event types.
   The `sylius_paypal:webhook_state` component renders the badge and the alert in the
   `sylius_paypal.admin.payment_method.grid.field.name.content.badges` and
   `sylius_admin.payment_method.update.content.form.sections.paypal_account` hooks.

   The edit page also shows the stored webhook URL next to the credentials, read-only, or "Not stored yet" when none
   is stored.

### PayPal permissions

1. **The merchant integration status of a PayPal payment method is read with its own credentials.**

   `Sylius\PayPalPlugin\Provider\MerchantIntegrationStatusProviderInterface` (`sylius_paypal.provider.merchant_integration_status`)
   reads `GET v1/customer/partners/{partner_id}/merchant-integrations/{merchant_id}` under the configured partner, with
   the access token the payment method uses for its other PayPal calls. It returns `null` for a payment method without
   a PayPal account yet and when the configured partner does not know the account (PayPal answers `404`, as for an
   account connected through the 2.x facilitator), and throws
   `Sylius\PayPalPlugin\Exception\MerchantIntegrationStatusUnavailableException` when the status cannot be read.
   Nothing reads it when the admin or the shop is visited: the Apple Pay and Google Pay toggles of the PayPal
   configuration form are stored as they are submitted, and the shop reads only the stored toggles.

   `Sylius\PayPalPlugin\Model\OnboardingStatus` carries the status PayPal gives each capability of the account
   (`capabilityStatus()`, e.g. `ACTIVE`, `PENDING` or `NEED_DATA`), and the active ones (`activeCapabilities()`,
   `hasActiveCapability()`). Its third constructor argument maps the capability names to their statuses.

1. **The scope a PayPal payment method is onboarded with is stored in its gateway config.**

   `Sylius\PayPalPlugin\Model\OnboardingScope::current()` gives the product, the secondary products, the capabilities
   (`Sylius\PayPalPlugin\Model\Capability` constants) and the features (`OnboardingScope::FEATURE_*` constants) the
   onboarding asks the seller to consent to, and `PayPalOnboardingUrlProvider` builds the onboarding URL from it. The
   onboarding stores it in the gateway config of the payment method it creates, under the `onboarding_scope` key, read
   through `PayPalGatewayConfig::onboardingScope()`.

   The payment method list and edit page compare the stored scope with the current one, regardless of case and without
   asking PayPal, through `Sylius\PayPalPlugin\Checker\PermissionsStateCheckerInterface`
   (`sylius_paypal.checker.permissions_state`). It returns a `Sylius\PayPalPlugin\Model\PermissionsState` whose
   `status()` is a `Sylius\PayPalPlugin\Model\PermissionsStatus`:

   - `UpToDate`: the stored scope has everything the current one asks for, and nothing is shown,
   - `OutOfDate`: the stored scope misses part of the current one (`missing()`), and the payment method gets a
     "PayPal permissions out of date" badge and alert,
   - `Unknown`: no scope is stored, as for a payment method onboarded on 2.x, and the payment method gets a
     "PayPal permissions unknown" badge and alert.

   The `sylius_paypal:permissions_state` component renders them in the
   `sylius_paypal.admin.payment_method.grid.field.name.content.badges` and
   `sylius_admin.payment_method.update.content.form.sections.paypal_account` hooks.

   The alert offers "Update PayPal permissions", which runs the onboarding again for the PayPal account of the payment
   method. It completes on `sylius_paypal_admin_update_permissions`
   (`POST /admin/payment-methods/{id}/paypal-permissions`) through
   `Sylius\PayPalPlugin\Onboarding\Processor\PermissionsUpdateProcessorInterface`
   (`sylius_paypal.onboarding.processor.permissions_update`), which returns a
   `Sylius\PayPalPlugin\Model\PermissionsUpdateResult`. It refuses another PayPal account and keeps the credentials
   and the webhook of the payment method. Once the seller has gone through the consent, it stores the current scope
   even when PayPal leaves some capabilities inactive, as the onboarding of a new payment method does: a capability
   PayPal does not offer the account or has denied would otherwise keep the payment method flagged after every
   consent. The admin is still told which capabilities PayPal has not activated.

   `Sylius\PayPalPlugin\Verifier\PermissionsVerifierInterface` (`sylius_paypal.verifier.permissions`) verifies the
   merchant integration status of the account, read from PayPal before the consent is offered (`verify()`) or returned
   by the onboarding after it (`verifyStatus()`). PayPal does not report the product, the secondary products and the
   features, so `verify()` requires the consent without asking PayPal when the stored scope misses any of them or no
   scope is stored. It returns a `Sylius\PayPalPlugin\Model\PermissionsVerification` whose `outcome()` is a
   `Sylius\PayPalPlugin\Model\PermissionsVerificationOutcome`:

   - `UpToDate`: every capability of the current scope is `ACTIVE` and, for `verify()`, the stored scope covers its
     product, secondary products and features, and the verifier stores the current scope in the payment method
     through `Sylius\PayPalPlugin\Updater\OnboardingScopeUpdaterInterface` (`sylius_paypal.updater.onboarding_scope`),
   - `AwaitingPayPal`: PayPal has not activated some of them, and a consent would not change it
     (`pendingCapabilities()`, e.g. `PENDING` or `NEED_DATA`),
   - `ConsentRequired`: the account lacks some of them, PayPal enables them on a request (`capabilitiesToRequest()`,
     e.g. `INACTIVE`), or the configured partner does not know the account.

   When the status cannot be read, `verify()` throws `MerchantIntegrationStatusUnavailableException` and the modal
   offers the consent anyway.

1. **The onboarding asks PayPal for vaulting the PayPal wallet.**

   `OnboardingScope::current()` asks for the `advanced_vaulting` secondary product
   (`OnboardingScope::SECONDARY_PRODUCT_ADVANCED_VAULTING`), the `PAYPAL_WALLET_VAULTING_ADVANCED` capability
   (`Capability::PAYPAL_WALLET_VAULTING_ADVANCED`) and the `BILLING_AGREEMENT` and `VAULT` features
   (`OnboardingScope::FEATURE_BILLING_AGREEMENT`, `OnboardingScope::FEATURE_VAULT`). `PayPalOnboardingUrlProvider`
   sends the capabilities and the features in lower case, like the product and the secondary products:

   ```diff
   -secondaryProducts=payment_methods&capabilities=APPLE_PAY,GOOGLE_PAY&features=PAYMENT,REFUND,ACCESS_MERCHANT_INFORMATION
   +secondaryProducts=payment_methods,advanced_vaulting&capabilities=apple_pay,google_pay,paypal_wallet_vaulting_advanced&features=payment,refund,access_merchant_information,billing_agreement,vault
   ```

   The status of the vaulting capability is read only together with the rest of the merchant integration status: at
   the end of the onboarding and when the permissions of the payment method are verified or updated. It is not
   stored and nothing reads it when the admin or the shop is visited. When PayPal reports the capability with a
   status other than `ACTIVE`, the `sylius_paypal.seller_onboarding_vaulting_not_active` message is shown with that
   status after the onboarding and the permissions update. Enabling the payment method does not depend on it, so
   `OnboardingStatusMessagesProviderInterface::provideBlocking()`, which `EnableSellerAction` uses, leaves it out of
   the reasons a payment method could not be enabled. Nothing is shown when PayPal does not list the
   capability at all. PayPal does not report the `BILLING_AGREEMENT` and `VAULT` features to the seller, so the
   stored onboarding scope is the only record that they were asked for.

   A PayPal payment method onboarded before has a stored scope that misses them, so it gets the "PayPal permissions
   out of date" badge and alert, and "Update PayPal permissions" asks the seller to consent to vaulting, even when
   PayPal already activated the vaulting capability of the account. Its webhook misses the `VAULT.PAYMENT-TOKEN.CREATED`
   and `VAULT.PAYMENT-TOKEN.DELETED` event types and is flagged out of date until
   `sylius-paypal:register-webhook-event-types` runs or "Update webhook" is used.

### Shop API and headless storefronts

1. **A PayPal Payment Request created through the shop API is validated.**

   `POST /api/v2/shop/orders/{tokenValue}/payment-requests` of a PayPal payment method answers `422` unless:

   - the action is `status`, or `capture` or `authorize` matching the payment method: `authorize` when it authorizes
     payments, `capture` otherwise. `notify`, which Sylius accepts on the shop API, is refused: PayPal notifies the
     store through webhooks only;
   - the payment method is a PayPal payment method of the order's channel;
   - the payload is `{"payment_source": "<source>"}` with a payment source enabled for the payment method. No other key
     is accepted. A `status` Payment Request takes no payload: it settles a `processing` payment from its PayPal
     order, e.g. once the payer is back from the bank.

   `PUT /api/v2/shop/payment-requests/{hash}` of a PayPal Payment Request answers `422` unless the payload is
   `{"payment_source": "<source>"}` with a payment source enabled for the payment method. It is checked only while the
   Payment Request is `new`, and not for a `status` Payment Request.

1. **The payer of a PayPal Payment Request created through the shop API can return to the headless storefront.**

   PayPal sends the payer back to the `return_url` and `cancel_url` of the PayPal order, which lead to the shop's
   `sylius_shop_payment_request_pay` route. Set `sylius_paypal.shop_api.return_url` to send the payer of a Payment Request
   created or restarted through the shop API to the headless storefront instead. The URL must contain `{hash}`, which is
   replaced with the Payment Request hash, and `payer_cancelled=1` is added to its query string for a cancelled payment:

   ```yaml
   sylius_paypal:
       shop_api:
           return_url: 'https://headless.example.com/paypal/return/{hash}'
   ```

   The storefront completes the payment with `PUT /api/v2/shop/payment-requests/{hash}`. Without the option, the payer
   returns to the shop as before.

   The URL is one value for all channels and locales, so a storefront with a domain per channel or a locale in its
   paths cannot be reached through it directly.

1. **The shop API payment configuration of a PayPal payment carries the PayPal Web SDK configuration.**

   `GET /api/v2/shop/orders/{tokenValue}/payments/{paymentId}/configuration` of a PayPal payment returns what a
   headless storefront needs to render the PayPal buttons, in the order's locale: `webSdkScriptUrl`,
   `webSdkInstanceConfig`, `amount`, `currency`, `countryCode`, `languageCode`, `sandbox`, `paymentSources` (the
   `payment_source` values `POST /api/v2/shop/orders/{tokenValue}/payment-requests` accepts for the payment),
   `payLaterEnabled` and `messagingInstanceConfig` (`null` when the Pay Later messaging is disabled). It is built from
   the new `Sylius\PayPalPlugin\Provider\PaymentSdkConfigurationProvider`, which the payment page uses as well.

   The `clientId`, `partnerAttributionId`, `orderId`, `orderToken`, `available_countries`, `cancelPayPalPaymentUrl` and
   `errorPayPalPaymentUrl` keys have been removed; the client id and the partner attribution id are part of
   `webSdkInstanceConfig`.

   `Sylius\PayPalPlugin\ApiPlatform\PayPalPayment` (`sylius_paypal.api_platform.paypal_payment`) has been renamed to
   `Sylius\PayPalPlugin\ApiPlatform\PaymentConfigurationProvider` (`sylius_paypal.api_platform.payment_configuration_provider`).
   It implements `Sylius\Bundle\ApiBundle\Payment\PaymentConfigurationProviderInterface` and takes only
   `PaymentSdkConfigurationProviderInterface`.

### PayPal API calls

1. **PayPal API requests are retried by a PSR-18 decorator.**

   `Sylius\PayPalPlugin\Client\RetryingHttpClient` (service `sylius_paypal.http_client.retrying`) wraps
   `sylius_paypal.http_client.logging` (see "Every PayPal API call is logged with its request, response and debug
   id"), which wraps `sylius_paypal.http_client`, and resends the very same request on network errors, `429`, `500`,
   `502`, `503` and `504`, with a jittered exponential backoff (250 ms doubled per attempt, capped at 2 s). A
   `Retry-After` of up to 2 seconds is honoured; a longer one ends the retries. A request keeps its `PayPal-Request-Id`
   and body on every attempt. `PayPalClient`, `AuthorizeClientApi` and `WebhookSignatureVerifier` send through it.

   The `sylius_paypal.request_trials_limit` parameter (default `5`) has been replaced by
   `sylius_paypal.api.max_attempts` (default `3`), the total number of attempts. The waits go through
   `Symfony\Component\Clock\ClockInterface` (the `sylius_paypal.clock` alias of `clock`), so `symfony/clock` is now
   required.

   Network errors of any PSR-18 client are now retried; before, only Guzzle's `ConnectException` was.
   The PayPal API is called through the new `sylius_paypal.http_client` alias of `sylius.http_client`, which 2.2
   injected directly; point the alias to a scoped HTTP client to set timeouts for the PayPal API.

1. **Failed PayPal API calls throw typed exceptions instead of returning the error body.**

   `PayPalClientInterface`, `AuthorizeClientApiInterface` and every API class built on them throw a
   `Sylius\PayPalPlugin\Exception\PayPalApiException` when PayPal answers outside `2xx`, after the retries and the
   access token refresh, or cannot be reached. They no longer return PayPal's error body as a result.

   | Exception | Thrown when |
   |---|---|
   | `PayPalApiConnectionException` | PayPal could not be reached |
   | `PayPalApiAuthenticationException` | PayPal answered `401`, or the token endpoint answered without a token |
   | `PayPalApiNotFoundException` | PayPal answered `404` |
   | `PayPalApiServerException` | PayPal answered `429` or `5xx` |
   | `PayPalApiRequestException` | PayPal answered any other status, such as `400`, `403` or `422` |

   The exception carries the request method and path, the status, PayPal's error name and message, the issues of
   its `details` (`getIssues()`, `hasIssue()`) with their descriptions (`getIssueDescriptions()`) and the
   `PayPal-Debug-Id` (`getDebugId()`). `getDescription()` puts the issue descriptions in place of PayPal's general
   message when PayPal gives them.

   The following exceptions have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Exception\PayPalApiTimeoutException` | `PayPalApiConnectionException` |
   | `Sylius\PayPalPlugin\Exception\PayPalAuthorizationException` | `PayPalApiAuthenticationException` |
   | `Sylius\PayPalPlugin\Exception\PayPalOrderUpdateException` | none, it was never thrown |
   | `Sylius\PayPalPlugin\Exception\PayPalApiErrorException` | `PayPalApiException` |

   The plugin's own callers handle the new exceptions as follows:

   - A refund PayPal refuses, of a payment or of its late capture, fails the refund Payment Request with PayPal's
     reason, shown to the admin, instead of passing as a success. A capture PayPal reports as fully refunded
     (`CAPTURE_FULLY_REFUNDED`) counts as refunded.
   - A capture lost to a `5xx` or a network error, or refused as already captured, unapproved or awaiting the payer,
     still reads the PayPal order, which decides the outcome as before. Any other refusal fails the Payment Request;
     when PayPal declines the instrument (`INSTRUMENT_DECLINED`), the reason asks for another payment method.
   - A capture whose amount or shipping address PayPal refuses to update, or whose order cannot be read for the
     3D Secure check, fails the Payment Request instead of capturing anyway.
   - A status Payment Request whose PayPal order cannot be read fails instead of completing.
   - A PayPal order PayPal refuses to create fails its Payment Request.
   - A tracking PayPal accepts without returning its id is marked as failed without being retried.

1. **Every PayPal API call is logged with its request, response and debug id.**

   `Sylius\PayPalPlugin\Client\LoggingHttpClient` (services `sylius_paypal.http_client.logging` and
   `sylius_paypal.psr18_client.onboarding.logging`) logs every attempt of a PayPal API call, the onboarding ones
   included, on the `paypal` channel: the method, URL, status and `PayPal-Debug-Id` in the message, the request and
   response headers and bodies in the context. A successful call is logged as `info`, a call PayPal rejected or that
   never reached it as `error`. Credentials (authorization headers, tokens, client credentials), the payer's
   personal data (name, contact details, address, card data) and the seller's email (`primary_email`, and
   `tracking_id`, which PayPal fills with it) are masked.

   PayPal asks to keep the logs of failed calls for at least two weeks, as it purges its own after that. Route the
   `paypal` channel accordingly, for example:

   ```yaml
   monolog:
       handlers:
           paypal_failures:
               type: rotating_file
               path: '%kernel.logs_dir%/paypal_failures.log'
               level: error
               max_files: 14
               channels: [paypal]
   ```

## Changes affecting customizations

### Onboarding

1. **The facilitator-based onboarding has been removed.**

   The onboarding no longer goes through `paypal.sylius.com`. The following classes, interfaces and services
   have been removed without a replacement:

   | Removed class / interface | Removed service id / alias |
   |---|---|
   | `Sylius\PayPalPlugin\Onboarding\Initiator\OnboardingInitiator` | `sylius_paypal.onboarding.initiator` |
   | `Sylius\PayPalPlugin\Onboarding\Initiator\OnboardingInitiatorInterface` | alias of `sylius_paypal.onboarding.initiator` |
   | `Sylius\PayPalPlugin\Onboarding\Processor\BasicOnboardingProcessor` | `sylius_paypal.onboarding.processor.basic` |
   | `Sylius\PayPalPlugin\Onboarding\Processor\OnboardingProcessorInterface` | alias of `sylius_paypal.onboarding.processor.basic` |
   | `Sylius\PayPalPlugin\Factory\PayPalPaymentMethodNewResourceFactory` | `sylius_paypal.factory.paypal_payment_method_new_resource` |

   The `sylius_paypal.facilitator_url` parameter has been removed as well. The admin create form for the
   `sylius_paypal` gateway no longer fills the payment method in from an `onboarding_id` query parameter.

   The onboarding runs in a PayPal window opened from the `sylius_paypal:live_onboarding_modal` component, which
   posts its result to the new `sylius_paypal_admin_complete_onboarding` route (`POST /admin/onboarding/complete`,
   `sylius_paypal.controller.complete_onboarding`); that controller creates the PayPal payment method.

   The `Sylius\PayPalPlugin\Model\PayPalGatewayConfig::ONBOARDING_ID` constant has been removed. The `onboarding_id`
   key stored in the gateway config by the facilitator-based onboarding is no longer read and can be left in place.

   The `sylius_merchant_id` gateway config key, the merchant id assigned by the facilitator, is no longer written,
   read or part of the PayPal configuration form, and can be left in place. The following
   have been removed from `Sylius\PayPalPlugin\Model\PayPalGatewayConfig`:
   - the `SYLIUS_MERCHANT_ID` constant
   - the `syliusMerchantId()` and `hasSyliusMerchantId()` methods

1. **`PayPalPaymentMethodEnabler` checks the seller's onboarding status directly with PayPal.**

   ```diff
    public function __construct(
   -    private ClientInterface $client,
   -    private string $baseUrl,
   +    private AuthorizeClientApiInterface $authorizeClientApi,
   +    private MerchantOnboardingStatusApiInterface $merchantOnboardingStatusApi,
        private ObjectManager $paymentMethodManager,
        private SellerWebhookRegistrarInterface $sellerWebhookRegistrar,
   -    private RequestFactoryInterface $requestFactory,
   +    private PartnerCredentialsProviderInterface $partnerCredentialsProvider,
    ) {
   ```

   When the seller's onboarding is not complete, the thrown `PaymentMethodCouldNotBeEnabledException` carries
   the `OnboardingStatus`, available through `getOnboardingStatus()`.

   In sandbox mode only the credentials are verified, as there is no partner to ask for the onboarding status.

1. **`PayPalPaymentMethodListener` no longer redirects to the facilitator.**

   ```diff
    public function __construct(
   -    private OnboardingInitiatorInterface $onboardingInitiator,
        private UrlGeneratorInterface $urlGenerator,
   -    private RequestStack $flashBagOrRequestStack,
   +    private RequestStack $requestStack,
   -    private PayPalPaymentMethodProviderInterface $payPalPaymentMethodProvider,
   -    private bool $isSandbox = false,
    ) {
   ```

1. **`EnableSellerAction` explains why the payment method could not be enabled.**

   ```diff
    public function __construct(
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private PaymentMethodEnablerInterface $paymentMethodEnabler,
   +    private OnboardingStatusMessagesProviderInterface $onboardingStatusMessagesProvider,
    ) {
   ```

   Instead of the general `sylius_paypal.payment_not_enabled` message, the admin is shown the reasons provided
   by `OnboardingStatusMessagesProviderInterface::provideBlocking()` for the seller's onboarding status.

1. **The sandbox credentials modal has been removed.**

   The sandbox is connected through the same PayPal onboarding as production (`sylius_paypal:live_onboarding_modal`
   with `sandbox: true`). The following has been removed:
   - `Sylius\PayPalPlugin\Twig\Component\PayPalSandboxModalComponent` (`sylius_paypal.twig.component.paypal_sandbox_modal`,
     `sylius_paypal:create_sandbox_modal`) and the `@SyliusPayPalPlugin/admin/shared/components/paypal_sandbox_modal.html.twig`
     template
   - `Sylius\PayPalPlugin\Creator\PayPalSandboxPaymentMethodCreator` and its interface
     (`sylius_paypal.creator.sandbox_payment_method`)
   - `Sylius\PayPalPlugin\Form\Type\PayPalSandboxCredentialsType` (`sylius_paypal.form.type.paypal_sandbox_credentials`) and
     `Sylius\PayPalPlugin\Model\PayPalSandboxCredentials`
   - the `sylius_paypal.invalid_paypal_sandbox_credentials` flash message

1. **`PayPalSandboxPaymentMethodCreatorInterface::PARTNER_ATTRIBUTION_ID` has been removed.**

   The BN code is not sandbox specific: it is sent as the `PayPal-Partner-Attribution-Id` header in production
   too, including the onboarding requests. Use `Sylius\PayPalPlugin\DependencyInjection\SyliusPayPalExtension::PARTNER_ATTRIBUTION_ID`
   or the `sylius_paypal.partner_attribution_id` parameter instead.

1. **`PayPalPaymentMethodProvider` has been removed.**

   A store no longer has a single PayPal payment method. `Sylius\PayPalPlugin\Provider\PayPalPaymentMethodProvider`,
   its interface (`sylius_paypal.provider.paypal_payment_method`) and `Sylius\PayPalPlugin\Exception\PayPalPaymentMethodNotFoundException`
   have been removed. Take the payment method of the payment, or the PayPal payment methods of a channel from
   `Sylius\PayPalPlugin\Resolver\PayPalPaymentMethodsResolverInterface::getInChannel()`.

1. **The following signatures have gained new optional arguments.**

   ```diff
    // Sylius\PayPalPlugin\Exception\PaymentMethodCouldNotBeEnabledException
   -public function __construct()
   +public function __construct(private readonly ?OnboardingStatus $onboardingStatus = null)
   ```

   ```diff
    // Sylius\PayPalPlugin\Exception\PayPalPluginException
   -public function __construct()
   +public function __construct(string $message = 'Could not load data from PayPal')
   ```

### PayPal API client

1. **`PayPalClient` takes the payment method and resolves the access token itself.**

   ```diff
    interface PayPalClientInterface
    {
   -    public function authorize(string $clientId, string $clientSecret): array;
   -
   -    public function get(string $url, string $token): array;
   +    public function get(PaymentMethodInterface $paymentMethod, string $url): array;

   -    public function post(string $url, string $token, ?array $data = null, array $extraHeaders = []): array;
   +    public function post(PaymentMethodInterface $paymentMethod, string $url, ?array $data = null, array $extraHeaders = []): array;

   -    public function patch(string $url, string $token, ?array $data = null): array;
   +    public function patch(PaymentMethodInterface $paymentMethod, string $url, ?array $data = null): array;
   +
   +    public function delete(PaymentMethodInterface $paymentMethod, string $url): array;
    }
   ```

   The client takes the token from `CacheAuthorizeClientApiInterface`. When PayPal answers `401`, it invalidates the
   cached token, fetches a fresh one and resends the request once. The request goes to the API of the payment
   method's mode (`HostProviderInterface::getApiBaseUrlForMode()`), the same one its token was issued by, and carries
   the `PayPal-Partner-Attribution-Id` of that payment method instead of the one of the channel in the request. The
   token request moved to `AuthorizeClientApi`.

   ```diff
    // Sylius\PayPalPlugin\Client\PayPalClient
    public function __construct(
   -    private ClientInterface $client,
   +    private ClientInterface $client, // sylius_paypal.http_client.retrying
        private LoggerInterface $logger,
        private UuidProviderInterface $uuidProvider,
   -    private PayPalConfigurationProviderInterface $payPalConfigurationProvider,
   -    private ChannelContextInterface $channelContext,
   +    private CacheAuthorizeClientApiInterface $authorizeClientApi,
   -    private string $baseUrl,
   +    private HostProviderInterface $hostProvider,
   -    private int $requestTrialsLimit,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private bool $loggingLevelIncreased = false,
    ) {
   ```

1. **The API classes take the payment method instead of an access token.**

   The first argument of the following methods changed from `string $token` to
   `Sylius\Component\Core\Model\PaymentMethodInterface $paymentMethod`:

   | Interface | Method |
   |---|---|
   | `Sylius\PayPalPlugin\Api\CompleteOrderApiInterface` | `complete()` |
   | `Sylius\PayPalPlugin\Api\CreateOrderApiInterface` | `create()` |
   | `Sylius\PayPalPlugin\Api\FindEligibleMethodsApiInterface` | `find()` |
   | `Sylius\PayPalPlugin\Api\GenericApiInterface` | `get()` |
   | `Sylius\PayPalPlugin\Api\OrderDetailsApiInterface` | `get()` |
   | `Sylius\PayPalPlugin\Api\RefundPaymentApiInterface` | `refund()` |
   | `Sylius\PayPalPlugin\Api\UpdateOrderAddressApiInterface` | `update()` |
   | `Sylius\PayPalPlugin\Api\UpdateOrderApiInterface` | `update()` |
   | `Sylius\PayPalPlugin\Api\UpdateWebhookApiInterface` | `updateEventTypes()`, renamed to `update()` |
   | `Sylius\PayPalPlugin\Api\WebhookApiInterface` | `register()` |
   | `Sylius\PayPalPlugin\PackageTracking\Api\AddTrackingApiInterface` | `add()` |

   `WebhookSignatureVerifierInterface::verify()` takes the payment method as its third argument instead of the
   token:

   ```diff
   -public function verify(Request $request, string $webhookId, string $token): bool;
   +public function verify(Request $request, string $webhookId, PaymentMethodInterface $paymentMethod): bool;
   ```

   `WebhookApi` and `UpdateWebhookApi` send through `PayPalClientInterface`, their only constructor argument now.
   `WebhookSignatureVerifier` takes the token from `CacheAuthorizeClientApiInterface`, recovers from a `401` the same
   way the client does and asks the API of the payment method's mode.

   ```diff
    // Sylius\PayPalPlugin\Api\WebhookApi, Sylius\PayPalPlugin\Api\UpdateWebhookApi
    public function __construct(
   -    private ClientInterface $client,
   -    private string $baseUrl,
   -    private RequestFactoryInterface $requestFactory,
   -    private StreamFactoryInterface $streamFactory,
   +    private PayPalClientInterface $client,
    ) {
   ```

   ```diff
    // Sylius\PayPalPlugin\Api\WebhookSignatureVerifier
    public function __construct(
   -    private ClientInterface $client,
   +    private ClientInterface $client, // sylius_paypal.http_client.retrying
   +    private CacheAuthorizeClientApiInterface $authorizeClientApi,
   -    private string $baseUrl,
   +    private HostProviderInterface $hostProvider,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
    ) {
   ```

1. **`GenericApi` only sends the PayPal credentials to the PayPal API.**

   `GenericApiInterface::get()` reads the absolute URLs PayPal links to, such as the `links` of a webhook event. It
   now sends the request through `PayPalClientInterface` only when the URL is an `https` URL of the API of the
   payment method's mode (`api.` or `api-m.`), without a port or credentials. Any other URL, including the API of the
   other mode, throws `Sylius\PayPalPlugin\Exception\UntrustedPayPalUrlException` before a request is sent. The
   exception implements `PermanentWebhookFailureInterface`, so a webhook event carrying such a link is not replayed.

   An error answered by PayPal throws a `PayPalApiException`, as for any other PayPal API call.

   ```diff
    // Sylius\PayPalPlugin\Api\GenericApi
    public function __construct(
   -    private ClientInterface $client,
   -    private RequestFactoryInterface $requestFactory,
   +    private PayPalClientInterface $client,
   +    private HostProviderInterface $hostProvider,
    ) {
   ```

1. **Services that used to fetch the access token no longer depend on the token cache.**

   The `CacheAuthorizeClientApiInterface $authorizeClientApi` argument has been removed from the constructors of:

   - `Sylius\PayPalPlugin\PackageTracking\Processor\ShipmentTrackingProcessor`
   - `Sylius\PayPalPlugin\Processor\PayPalPaymentSettlementProcessor`
   - `Sylius\PayPalPlugin\Provider\EligibleRedirectPaymentSourcesProvider`
   - `Sylius\PayPalPlugin\Provider\WebhookIdProvider`
   - `Sylius\PayPalPlugin\Registrar\SellerWebhookEventTypesRegistrar`
   - `Sylius\PayPalPlugin\Verifier\WebhookRequestVerifier`

   `Sylius\PayPalPlugin\Registrar\SellerWebhookRegistrar` has lost its first argument,
   `AuthorizeClientApiInterface $authorizeClientApi`.

1. **`AuthorizeClientApi` takes the mode, returns an `AccessToken` and requests it itself.**

   ```diff
    interface AuthorizeClientApiInterface
    {
   -    public function authorize(string $clientId, string $clientSecret): string;
   +    /** @throws PayPalApiException */
   +    public function authorize(string $clientId, string $clientSecret, bool $sandbox): AccessToken;
    }
   ```

   The token is requested from the API of the given mode. `Sylius\PayPalPlugin\Model\AccessToken` carries the token
   (`value()`) and the lifetime PayPal gives it (`expiresIn()`). A response without the token or its lifetime throws
   `PayPalApiAuthenticationException` instead of returning an empty string.

   ```diff
    // Sylius\PayPalPlugin\Api\AuthorizeClientApi
    public function __construct(
   -    private PayPalClientInterface $payPalClient,
   +    private ClientInterface $client, // sylius_paypal.http_client.retrying
   +    private RequestFactoryInterface $requestFactory,
   +    private StreamFactoryInterface $streamFactory,
   +    private HostProviderInterface $hostProvider,
    ) {
   ```

1. **The access token is cached for the lifetime PayPal gives it, in one row per payment method.**

   `CacheAuthorizeClientApi` keeps the token until five minutes before the `expires_in` PayPal returns, instead of a
   fixed hour, and refreshes the payment method's row in place instead of deleting and inserting it. For a payment
   method that is not saved yet, as during the onboarding, the token is fetched without being stored. Saving a PayPal
   payment method in the admin removes its cached token (`sylius_paypal.listener.remove_cached_access_token`, on
   `sylius.payment_method.pre_update`), so changed credentials take effect at once.

   `CacheAuthorizeClientApiInterface` has gained `invalidate(PaymentMethodInterface $paymentMethod): void`, which
   expires the cached token, and the constructor takes the clock and the new `PayPalCredentialsRepositoryInterface`
   (`sylius_paypal.repository.paypal_credentials`). Its `addIfAbsent()` stores the first token of a payment method and
   skips it when another process has stored one meanwhile; the token just fetched is then used without being stored,
   instead of failing on the unique `payment_method_id`:

   ```diff
    // Sylius\PayPalPlugin\Api\CacheAuthorizeClientApi
    public function __construct(
        private ObjectManager $payPalCredentialsManager,
   -    private ObjectRepository $payPalCredentialsRepository,
   +    private PayPalCredentialsRepositoryInterface $payPalCredentialsRepository,
        private AuthorizeClientApiInterface $authorizeClientApi,
        private UuidProviderInterface $uuidProvider,
   +    private ClockInterface $clock,
    ) {
   ```

   ```diff
    interface PayPalCredentialsInterface
    {
   +    public function id(): string;
   +
        // ...
   -    public function isExpired(): bool;
   +    public function refresh(string $accessToken, \DateTime $creationTime, int $expiresIn): void;
   +
   +    public function expire(): void;
   +
   +    public function isExpired(\DateTimeInterface $now): bool;
    }
   ```

   The `sylius_paypal_plugin_pay_pal_credentials.payment_method_id` column is now unique. The
   `Version20261014120000` (MySQL) and `Version20261014120001` (PostgreSQL) migrations delete the cached tokens
   before adding the unique index; the tokens are fetched again on the next request.

1. **A Payment Request captures its PayPal order and refunds its capture under a request id derived from the request.**

   ```diff
    interface CompleteOrderApiInterface
    {
   -    public function complete(string $token, string $orderId): array;
   +    public function complete(PaymentMethodInterface $paymentMethod, string $orderId, ?string $requestId = null): array;
    }
   ```

   ```diff
    interface RefundPaymentApiInterface
    {
        public function refund(
            PaymentMethodInterface $paymentMethod,
            string $paymentId,
            string $payPalAuthAssertion,
            string $invoiceNumber,
            string $amount,
            string $currencyCode,
   +        ?string $requestId = null,
        ): array;
    }
   ```

   `CapturePayPalOrderPaymentRequestHandler` passes `{payment request id}-capture` as the `PayPal-Request-Id`, so
   reprocessing the same Payment Request makes PayPal return the stored result of the first capture instead of
   capturing again. It locks the Payment and then the Payment Request (`PESSIMISTIC_WRITE`) before reading its
   state, so the buyer's return and the `CHECKOUT.ORDER.APPROVED` webhook capturing it at the same time handle it
   one after the other, in the same lock order as the webhook that creates a notify Payment Request of the Payment.
   `RefundPayPalPaymentRequestHandler` passes the payment request id, so reprocessing a
   refund Payment Request returns the first refund instead of refunding again. Without a request id, a random one
   is used, as before.

   The PayPal order of a Payment Request carries the Payment Request hash as the `custom_id` of its purchase unit, and
   its return and cancel URLs are given by the caller instead of being built from payer action nonces:

   ```diff
    // Sylius\PayPalPlugin\Api\CreateOrderApiInterface
    public function create(
   -    string $token,
   +    PaymentMethodInterface $paymentMethod,
        PaymentInterface $payment,
        string $referenceId,
   -    /* string $paymentSource = PayPalPaymentSourceProviderInterface::PAYPAL, */
   -    /* ?string $payerActionReturnNonce = null, */
   -    /* ?string $payerActionCancelNonce = null, */
   +    string $paymentSource = PayPalPaymentSourceProviderInterface::PAYPAL,
   +    ?string $customId = null,
   +    ?string $requestId = null,
   +    ?string $returnUrl = null,
   +    ?string $cancelUrl = null,
    ): array;
   ```

   ```diff
    // Sylius\PayPalPlugin\Factory\PayPalOrderFactoryInterface
    public function create(
        PaymentInterface $payment,
        string $referenceId,
        string $paymentSource = PayPalPaymentSourceProviderInterface::PAYPAL,
   -    ?string $payerActionReturnNonce = null,
   -    ?string $payerActionCancelNonce = null,
   +    ?string $customId = null,
   +    ?string $returnUrl = null,
   +    ?string $cancelUrl = null,
    ): PayPalOrder;
   ```

   ```diff
    // Sylius\PayPalPlugin\Factory\PurchaseUnitFactoryInterface
    public function create(
        PaymentInterface $payment,
        string $referenceId,
        ?string $merchantId = null,
        bool $withItemTaxes = true,
   +    ?string $customId = null,
    ): PayPalPurchaseUnit;
   ```

1. **`OrderDetailsApiInterface::get()` returns a `PayPalOrderDetails` object.**

   `Sylius\PayPalPlugin\Api\OrderDetailsApiInterface::get()` returns `Sylius\PayPalPlugin\Model\PayPalOrderDetails`
   instead of the raw PayPal order array. It reads the order status, intent, first purchase unit, capture,
   authorization, and the shipping (`PayPalShipping` with a `PayPalAddress`) and the payer (`Payer`) chosen in the
   wallet; `paymentSource()` keeps PayPal's raw array. Build one from a PayPal order array, e.g. a webhook resource, with
   `Sylius\PayPalPlugin\Mapper\PayPalOrderDetailsMapperInterface::map()` (`sylius_paypal.mapper.paypal_order_details`).

   ```diff
   -public function get(PaymentMethodInterface $paymentMethod, string $orderId): array;
   +public function get(PaymentMethodInterface $paymentMethod, string $orderId): PayPalOrderDetails;
   ```

   ```diff
    // Sylius\PayPalPlugin\Api\OrderDetailsApi
    public function __construct(
        private PayPalClientInterface $client,
   +    private PayPalOrderDetailsMapperInterface $payPalOrderDetailsMapper,
    ) {
   ```

   `Sylius\PayPalPlugin\Verifier\PaymentAmountVerifierInterface::verify()` takes it as well; without it the amount
   still comes from the payment details:

   ```diff
   -public function verify(PaymentInterface $payment, array $paypalOrderDetails = []): void;
   +public function verify(PaymentInterface $payment, ?PayPalOrderDetails $payPalOrderDetails = null): void;
   ```

   The following take it, or its `PayPalAddress`, instead of PayPal's array as well:

   ```diff
    // Sylius\PayPalPlugin\Verifier\ThreeDSecureVerifierInterface
   -public function verify(array $paypalOrderDetails): void;
   +public function verify(PayPalOrderDetails $payPalOrderDetails): void;
   ```

   ```diff
    // Sylius\PayPalPlugin\Processor\PaymentSettlementProcessorInterface
   -public function settle(PaymentInterface $payment, ?array $payPalOrderDetails = null): void;
   +public function settle(PaymentInterface $payment, ?PayPalOrderDetails $payPalOrderDetails = null, ?string $payPalOrderId = null): void;
   ```

   ```diff
    // Sylius\PayPalPlugin\Factory\ExpressOrderAddressFactoryInterface
   -public function createFromPurchaseUnit(array $purchaseUnit, ?string $phoneNumber): AddressInterface;
   +public function createFromPayPalOrder(PayPalOrderDetails $payPalOrder): AddressInterface;
   ```

   ```diff
    // Sylius\PayPalPlugin\Factory\PayPalShippingAddressFactoryInterface
   -public function create(array $payPalShippingAddress): AddressInterface;
   +public function create(PayPalAddress $payPalShippingAddress): AddressInterface;
   ```

   `ShippingCallbackAction` maps the PayPal order it is called with:

   ```diff
    // Sylius\PayPalPlugin\Controller\ShippingCallbackAction
    public function __construct(
        private CallbackSignatureVerifierInterface $signatureVerifier,
        private PaypalPaymentQueryInterface $paypalPaymentQuery,
        private ChannelAvailableCountriesProviderInterface $availableCountriesProvider,
   +    private PayPalOrderDetailsMapperInterface $payPalOrderDetailsMapper,
        private PayPalShippingAddressFactoryInterface $shippingAddressFactory,
        private ShippingOptionsResolverInterface $shippingOptionsResolver,
        private ShippingCallbackResponseFactoryInterface $responseFactory,
        private ShippingCallbackAmountProviderInterface $amountProvider,
    ) {
   ```

### Payum and the checkout

1. **The Payum gateway of PayPal has been removed.**

   Every PayPal flow runs through Payment Requests, so the plugin no longer registers a Payum gateway factory for
   `sylius_paypal` and no longer refers to Payum or PayumBundle. A PayPal gateway config that still uses Payum has
   no payment page; the upgrade migration moves the configs saved by 2.x off Payum. Sylius itself turns `use_payum`
   off in the payment method form, as no Payum gateway is registered for PayPal, and the onboarding turns it off on
   the gateway config it creates. The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Payum\Factory\PayPalGatewayFactory` (`sylius_paypal.gateway_factory_builder`) | the `sylius_paypal` Payment Request command provider (`sylius_paypal.command_provider`) |
   | `Sylius\PayPalPlugin\Payum\Action\AuthorizeAction` (`sylius_paypal.payum.action.authorize`) | none, the PayPal order is created by the `capture` or `authorize` Payment Request |
   | `Sylius\PayPalPlugin\Payum\Action\CaptureAction` (`sylius_paypal.payum.action.capture`) | `Sylius\PayPalPlugin\CommandHandler\CreatePayPalOrderPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Payum\Action\CompleteOrderAction` (`sylius_paypal.payum.action.complete_order`) and `Sylius\PayPalPlugin\Payum\Request\CompleteOrder` | `Sylius\PayPalPlugin\CommandHandler\CapturePayPalOrderPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Payum\Action\StatusAction` | `Sylius\PayPalPlugin\CommandHandler\StatusPaymentRequestHandler` |
   | `Sylius\PayPalPlugin\Payum\Action\ResolveNextRouteAction` (`sylius_paypal.payum.action.resolve_next_route`) | `Sylius\PayPalPlugin\OrderPay\Provider\CaptureHttpResponseProvider` |

   `Sylius\PayPalPlugin\Resolver\CapturePaymentResolver` creates the PayPal order through
   `Sylius\PayPalPlugin\Creator\PayPalOrderCreatorInterface` (`sylius_paypal.creator.paypal_order`) instead of
   executing the Payum `Capture` request:

   ```diff
   -public function __construct(private Payum $payum)
   +public function __construct(private PayPalOrderCreatorInterface $payPalOrderCreator)
   ```

1. **The PayPal payment cancellation endpoint has been removed.**

   `Sylius\PayPalPlugin\Controller\CancelPayPalPaymentAction` (`sylius_paypal.controller.cancel_paypal_payment`) and
   its route `sylius_paypal_shop_cancel_payment` (`POST /cancel-pay-pal-payment`) have been removed. They cancelled
   the payment of a PayPal order and gave the order a new one. The shop buttons close the wallet through
   `sylius_paypal_shop_cancel_order`, and the shop API payment configuration no longer hands the URL to headless
   clients. A headless client whose buyer closes the wallet calls nothing: the payment stays `new`, and the next
   `capture` Payment Request creates another PayPal order.

### Templates

1. **The templates of the PayPal gateway configuration fields have moved to `form/sections`.**

   They now sit next to the other templates of the payment method form, as in Sylius Admin. Move your overrides:

   | 2.2 | 3.0 |
   |---|---|
   | `@SyliusPayPalPlugin/admin/payment_method/form/section/gateway_configuration/client_id.html.twig` | `@SyliusPayPalPlugin/admin/payment_method/form/sections/gateway_configuration/client_id.html.twig` |
   | `@SyliusPayPalPlugin/admin/payment_method/form/section/gateway_configuration/client_secret.html.twig` | `@SyliusPayPalPlugin/admin/payment_method/form/sections/gateway_configuration/client_secret.html.twig` |

   The templates of the fields added in 3.0 are in the same directory.

1. **The create PayPal payment method modal starts the onboarding.**

   `@SyliusPayPalPlugin/admin/payment_method/grid/confirmation_modal_create_paypal.html.twig` renders the
   `sylius_paypal:live_onboarding_modal` component instead of `sylius_admin:confirmation_modal` with a link to the
   create form. The create dropdown of the payment method list offers both the production and the sandbox onboarding,
   whatever the mode and however many PayPal payment methods exist; 2.2 offered one of them, and only while no PayPal
   payment method existed. Rework overrides of these templates on top of the 3.0 ones.

## Removals

1. **The SFTP payouts report download has been removed.**

   The "Report" action of the payment methods list logged into `reports.paypal.com` (or `reports.sandbox.paypal.com`)
   with the SFTP credentials of the gateway config and downloaded yesterday's
   `PYT.<Ymd>.<partner_attribution_id>.R.0.2.0.CSV`. PYT is PayPal's Payouts Reconciliation report: a partner report,
   named after the partner's BN code, that reconciles the payouts a partner makes to its sellers. The plugin always
   looked for the Sylius one on the merchant's own SFTP account. A merchant paid through PayPal Complete Payments
   receives the funds directly, so Sylius makes no payouts and the merchant never receives that file. The download
   could only fail with `PayPalReportDownloadException`.

   For reconciliation, use the reports PayPal provides for your own account, such as the Activity, Settlement and
   Transaction Detail reports, in the PayPal dashboard or on your SFTP account.

   The following classes, interfaces and services have been removed without a replacement:

   | Removed class / interface | Removed service id / alias |
   |---|---|
   | `Sylius\PayPalPlugin\Controller\DownloadPayoutsReportAction` | `sylius_paypal.controller.download_payouts_report` |
   | `Sylius\PayPalPlugin\Downloader\SftpPayoutsReportDownloader` | `sylius_paypal.downloader.report` |
   | `Sylius\PayPalPlugin\Downloader\PayoutsReportDownloaderInterface` | `Sylius\PayPalPlugin\Downloader\ReportDownloaderInterface` alias of `sylius_paypal.downloader.report` |
   | `Sylius\PayPalPlugin\Exception\PayPalReportDownloadException` | |
   | `Sylius\PayPalPlugin\Model\Report` | |

   The following have been removed as well:
   - the `sylius_paypal_admin_download_payouts_report` route (`GET /admin/download/payouts-report/{id}`)
   - the `download_report` item action of the `sylius_admin_payment_method` grid, its
     `@SyliusPayPalPlugin/admin/payment_method/grid/action/download_report.html.twig` template and the
     `sylius_paypal.report` translation
   - the `sylius_paypal.client.sftp` service (`phpseclib3\Net\SFTP`) and the `sylius_paypal.reports_sftp_host` parameter
   - the `reports_sftp_username` and `reports_sftp_password` fields of `Sylius\PayPalPlugin\Form\Type\PayPalConfigurationType`,
     their `reports` group under `sylius_admin.payment_method.update.content.form.sections.gateway_configuration.sylius_paypal.configuration`
     and its `reports_sftp_username` and `reports_sftp_password` hooks
     (`sylius_admin.payment_method.update.content.form.sections.gateway_configuration.sylius_paypal.configuration.reports`), their
     `@SyliusPayPalPlugin/admin/payment_method/form/section/gateway_configuration/reports_sftp_{username,password}.html.twig`
     templates and the `sylius_paypal.reports_sftp`, `sylius_paypal.sftp_username` and `sylius_paypal.sftp_password`
     translations
   - the `REPORTS_SFTP_USERNAME` and `REPORTS_SFTP_PASSWORD` constants and the `reportsSftpUsername()` and
     `reportsSftpPassword()` methods of `Sylius\PayPalPlugin\Model\PayPalGatewayConfig`
   - the `phpseclib/phpseclib` dependency; require it in your application if your code uses it

   The onboarding no longer stores the `reports_sftp_username` and `reports_sftp_password` keys, and the upgrade
   migrations drop them from the gateway configs saved by 2.x.

1. **Unused translations have been removed.**

   The `sylius_paypal.back_to_store`, `sylius_paypal.billing_info`,
   `sylius_paypal.credit_card`, `sylius_paypal.credit_card_number`, `sylius_paypal.enable_paypal` and
   `sylius_paypal.invalid_form` messages are no longer used by any template and have been removed from every locale.
   Define them in your application if your templates use them.

1. **`OrderProviderInterface::provideOrderByToken()` has been removed.**

   Nothing has looked an order up by its token since the 2.x checkout controllers were removed.
   `Sylius\PayPalPlugin\Provider\OrderProviderInterface::provideOrderByToken()`, its implementation in
   `Sylius\PayPalPlugin\Provider\OrderProvider` and `Sylius\PayPalPlugin\Exception\OrderNotFoundException::withToken()`
   have been removed. Use `OrderRepositoryInterface::findOneByTokenValue()` instead.

1. **The classes and arguments deprecated since 1.x have been removed.**

   The following have been removed:

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Provider\PaymentProvider` and its interface (`sylius_paypal.provider.payment`) | `Sylius\PayPalPlugin\Repository\Query\PaypalPaymentQueryInterface` |
   | `Sylius\PayPalPlugin\Processor\PayPalAddressProcessor` and its interface (`sylius_paypal.processor.paypal_address`) | none |
   | `Sylius\PayPalPlugin\Provider\FlashBagProvider` | the `flashes` bag of the session, from `RequestStack::getSession()` |

   The `$flashBagOrRequestStack` argument of `Sylius\PayPalPlugin\Controller\CancelPayPalOrderAction`,
   `Sylius\PayPalPlugin\Controller\PayPalPaymentOnErrorAction` and
   `Sylius\PayPalPlugin\Listener\PayPalPaymentMethodListener` has been renamed to `$requestStack`. Update it if your
   service definitions or code pass it as a named argument.

   `Sylius\PayPalPlugin\Controller\CancelPayPalOrderAction` takes only the `RequestStack`:

   ```diff
    public function __construct(
   -    private ?PaymentProviderInterface $paymentProvider,
   -    private ?OrderRepositoryInterface $orderRepository,
   -    private RequestStack $flashBagOrRequestStack,
   +    private RequestStack $requestStack,
    )
   ```

   `Sylius\PayPalPlugin\Processor\LocaleProcessor` requires its
   `Sylius\PayPalPlugin\Resolver\SupportedLocaleResolverInterface` and no longer resolves a locale on its own:

   ```diff
    public function __construct(
   -    private readonly ?SupportedLocaleResolverInterface $supportedLocaleResolver = null,
   +    private readonly SupportedLocaleResolverInterface $supportedLocaleResolver,
    )
   ```

1. **The leftovers deprecated in 2.2 have been removed.**

   | Removed | Replacement |
   |---|---|
   | `Sylius\PayPalPlugin\Api\CreateOrderApi::PAYPAL_INTENT_CAPTURE` | `Sylius\PayPalPlugin\Model\PayPalOrder::INTENT_CAPTURE` |
   | `Sylius\PayPalPlugin\Api\IdentityApi` and its interface (`sylius_paypal.api.identity`) | none |
   | the `sylius_is_paypal_enabled` Twig function and `Sylius\PayPalPlugin\Twig\PayPalExtension::isPayPalEnabled()` | none |
   | the `enable_paypal` main action of the `sylius_admin_payment_method` grid, its `enable_paypal` action type and the `@SyliusPayPalPlugin/admin/payment_method/grid/action/enable_paypal.html.twig` template | the PayPal row of the admin payment method list |
   | the `orderID` key of the `CreatePayPalOrderFromCartAction` and `PreUpgradeCheckoutController::completePayPalOrderAction()` responses | `orderId` |
   | the `mode` hookable of `sylius_admin.payment_method.update.content.form.sections`, its `@SyliusPayPalPlugin/admin/payment_method/form/sections/mode.html.twig` template and the `sylius_paypal.mode_sandbox_description`, `sylius_paypal.mode_production_description` and `sylius_paypal.mode_sandbox_go_live` translations | the mode badge in `@SyliusPayPalPlugin/admin/payment_method/form/sections/paypal_account.html.twig` |

   `Sylius\PayPalPlugin\Repository\Query\PaypalPaymentQueryInterface::getForUpdateByOrderId()` and
   `getForCancellationByOrderId()` return `PaymentInterface` instead of `?PaymentInterface`; they throw
   `PaymentNotFoundException` when no payment is found.

1. **Constructor arguments that were optional in 2.2 are required.**

   The arguments that 2.2 added as optional are required, and the fallbacks used without them have been removed:

   | Class | Change |
   |---|---|
   | `Sylius\PayPalPlugin\Api\CreateOrderApi` | takes only `PayPalClientInterface` and `PayPalOrderFactoryInterface` |
   | `Sylius\PayPalPlugin\Api\UpdateOrderApi` | takes only `PayPalClientInterface` and `PurchaseUnitFactoryInterface` |
   | `Sylius\PayPalPlugin\Factory\PayPalItemFactory` | requires `UrlGeneratorInterface` |
   | `Sylius\PayPalPlugin\Provider\PayPalItemDataProvider` | requires `PayPalItemFactoryInterface` |
   | `Sylius\PayPalPlugin\Factory\PayPalOrderFactory` | requires `UrlGeneratorInterface`, `ShippingCallbackUrlProviderInterface`, `ExperienceContextProviderInterface`, `PayPalPaymentSourceProviderInterface` and `PaymentAuthorizationCheckerInterface` |
   | `Sylius\PayPalPlugin\Provider\ExperienceContextProvider` | requires `CurrentPayPalLocaleProviderInterface`; no longer falls back to the locale of the order |
   | `Sylius\PayPalPlugin\Factory\ExpressOrderAddressFactory` | requires `PayPalShippingAddressFactoryInterface` |
   | `Sylius\PayPalPlugin\Controller\PayPalPaymentOnErrorAction` | requires `PaypalPaymentQueryInterface`, `StateMachineInterface`, `OrderProcessorInterface`, `ObjectManager` and `PayerActionCheckerInterface` |

   `Sylius\PayPalPlugin\Model\PayPalOrder` no longer takes the order, and requires the payment source. It no longer
   sends the `application_context`; the shipping preference is part of the experience context of the payment source:

   ```diff
    public function __construct(
   -    private readonly OrderInterface $order,
        private readonly PayPalPurchaseUnit $payPalPurchaseUnit,
        private readonly string $intent,
   -    private readonly ?array $paymentSource = null,
   +    private readonly array $paymentSource,
        private readonly ?string $processingInstruction = null,
    )
   ```

## Deprecations

Everything below will be removed in 4.0:

1. The `sylius_paypal_shop_pre_upgrade_*` routes, and the 2.x route names kept as their aliases, with the internal
   `Sylius\PayPalPlugin\Controller\PreUpgradeCheckoutController` (`sylius_paypal.controller.pre_upgrade_checkout`),
   `Sylius\PayPalPlugin\Checker\PreUpgradePayPalOrderChecker` and its interface
   (`sylius_paypal.checker.pre_upgrade_paypal_order`) and
   `Sylius\PayPalPlugin\Processor\PreUpgradePayPalOrderSettlementProcessor`
   (`sylius_paypal.processor.pre_upgrade_paypal_order_settlement`) that serve them. See "The 2.x shop URLs of the
   PayPal checkout lead to the 3.0 checkout".
1. The `sylius_paypal.sandbox` configuration option and the `SYLIUS_PAYPAL_SANDBOX_ENABLED` environment variable,
   read only by the upgrade migrations, with the internal
   `Sylius\PayPalPlugin\Doctrine\Migrations\SandboxModeAwareMigrationInterface`,
   `Sylius\PayPalPlugin\Doctrine\Migrations\SandboxModeAwareMigrationFactory`
   (`sylius_paypal.doctrine.migrations.sandbox_mode_aware_factory`) and
   `Sylius\PayPalPlugin\DependencyInjection\Compiler\SandboxModeAwareMigrationFactoryPass` that pass them to the
   migrations. See "The mode of a PayPal payment method is stored in its gateway config and set by the onboarding".
1. `WebhookUrlProviderInterface::LEGACY_PATH`. See "PayPal webhooks are registered on the `/payment-methods/{code}`
   endpoint of their payment method".
