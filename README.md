

# wallee PlentyONE
This repository contains the PlentyONE extension that enables to process payments with [wallee](https://www.wallee.com/).

###### To use this extension, a [wallee](https://www.wallee.com/) account is required.

## Requirements

* [PlentyONE 7](https://www.plentyone.com/)
* [IO](https://marketplace.plentyone.com/plugins/channels/online-shops/io_4696)
* [Ceres](https://marketplace.plentyone.com/plugins/channels/online-shops/ceres_4697)

## Required setup: "Already paid" payment method

To handle orders with a total of 0 (e.g. a 100% discount coupon), enable plentyShop's placeholder payment method **Already paid**. The wallee payment methods are hidden for such orders, and the order is completed with Already paid instead.

1. **Setup » Assistants » Plugins » _your plugin set_ » plentyShop LTS » _your client_**: in the **Online store** step, select the delivery countries under **Offer placeholder payment method Already paid in the checkout**, then click **Finalise**.
2. **Setup » CRM » Classes**: for each customer class, add **Already paid** to **Allowed payment methods** and save.

Without this setup, customers cannot complete checkout for orders with a total of 0.  
See the [plentyShop LTS manual](https://knowledge.plentyone.com/en-gb/manual/main/online-store/setting-up-ceres.html#295) for details.

## Documentation

* [Documentation](@WalleeDocPath(/docs/en/documentation.html))

## PWA Installation
For using the [PlentyONE PWA](https://github.com/plentymarkets/plentyshop-pwa), you'll need to add these files in the PWA project:

*   **Vue Page**: `resources/js/pages/payment-selection/` → `apps/web/app/pages/payment-selection/`
*   **Express Checkout Page**: `resources/js/pages/express-checkout.vue` → `apps/web/app/pages/express-checkout.vue`
*   **Express Checkout Buttons**: `resources/js/components/ExpressCheckoutButtons/` → `apps/web/app/components/ExpressCheckoutButtons/`. Then add `<ExpressCheckoutButtons class="mt-4" />` to `apps/web/app/pages/cart.vue`, inside the `<client-only>` block below `PayPalExpressButton`.
*   **Client Plugin**: `resources/js/wallee.client.ts` → `apps/web/app/plugins/wallee.client.ts`
*   **Middleware**: Update `apps/server/middleware.config.ts` using snippets from `resources/js/middleware.config.ts`.

If you installed an earlier version, delete `[transactionId].vue` from the payment selection page: it is now `[[transactionId]].vue`.

### Express Checkout

Express Checkout shows wallet buttons, such as Apple Pay and Google Pay, on the cart page of the PWA. The customer skips the checkout form: the wallet supplies the address and the delivery option.

1. Install the PWA files above.
2. In the plugin configuration, enable **Offer Express Checkout in the cart (PWA only)**. To try it without real payments, also enable **Use the test environment for Express Checkout**.
3. Rebuild and deploy the plugin set.

Things to know:

*   Delivery options are calculated per country. If the postcode changes the shipping costs, the customer returns to the cart and nothing is charged.
*   Export countries, seen from the country of the shop's default location, are only offered if **Amounts in orders for export deliveries** is set to **Gross** in the accounting settings of the location, or if the location has its own entry for the country under **Country-specific VAT rates**. Visitors whose own country is an export country that is not offered see no wallet buttons.
*   Customers who see net prices see no wallet buttons.
*   If the cart page shows no wallet buttons, the browser console says why. The customer sees no message.
*   The customer does not see the terms and conditions checkbox of the checkout.
*   Apple Pay needs HTTPS and a registered domain.

### Local development (running the PWA against a WAF-protected shop)

When the PlentyONE backend (the REST API the middleware calls, e.g. `*.plentymarkets.com` — not the
PWA app) sits behind a WAF (e.g. CloudFront), its SSRF rules reject any `register-return` request
whose body contains a loopback origin (`http://localhost`, `127.0.0.1`, `0.0.0.0`). That makes
`register-return` return `403` locally, so `isPwaContext` stays `false` and the hosted payment page
never opens. The middleware snippet already rewrites a loopback origin to the IPv6 loopback `[::1]`,
which the WAF accepts and the browser still resolves to localhost. For the whole
flow (payment page **and** the post-payment return landing back on the PWA in the same session, so
the shopper is not asked to re-authenticate) run everything on the `[::1]` origin:

1. In `apps/web/.env` set `USE_IPV6=true` and `MIDDLEWARE_CLIENT_URL=http://[::1]:8181`.
2. In `apps/server/src/index.ts` add `http://[::1]:3000` to the `cors.origin` list.
3. In `apps/web/nuxt.config.ts` let `shopCore.apiUrl` read `MIDDLEWARE_CLIENT_URL` (falling back to
   the existing value), so the browser talks to the middleware on the same `[::1]` host.
4. Browse the shop on **`http://[::1]:3000`** for the entire flow (not `localhost`).

None of this affects real deployments: their origin is a public domain, never loopback, so the
rewrite is inert and these local-only settings are unset.

## License

Please see the [license file](@WalleeRepoPath(LICENSE)) for more information.