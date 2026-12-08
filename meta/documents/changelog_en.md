# Release Notes for wallee

## v2.2.4 (2026-12-08)
- Set opacity to 1 on redirect overlay in PWA

## v2.2.3 (2026-11-12)
- Fixed issue with payment methods not installing on first install

## v2.2.2 (2026-11-10)
- Fixed problem which forced payment process for 0 value transactions
- Fixed issue with refund rounding

## v2.2.1 (2026-09-29)
- Hardened access control for invoice and packing slip downloads
- Hardened access control for payment retry, cart restore and order checkout data endpoints
- Document download routes are now registered with and without a trailing slash
- Access key generation can no longer affect the order confirmation page
- PWA: limited XMLHttpRequest patching to the checkout page

## v2.2.0 (2026-08-11)
- Added support for Plenty PWA
- Reverted rounding on refunds for stability
- Fixed issue with Item Id not transmitting correctly

## v2.1.8 (2026-02-25)
- Separated sku from variant id in portal data (for documents)
- Added support for webhook signatures
- Fixed rounding on refunds

## v2.1.7 (2025-11-19)
- Update documentation.

## v2.1.6 (2025-10-30)
- Updated SDK to include new CA Bundle

## v2.1.5 (2025-09-24)
- Updated plugin author
- Further refined available payment methods

## v2.1.4 (2025-09-08)
- Refined available payment methods

## v2.1.3 (2025-06-24)
- Update documentation to indicate how to run partial refunds

## v2.1.2 (2025-06-18)
- Removed debugging timing log

## v2.1.1 (2025-05-20)
- Removed debugging timing log

## v2.1.0 (2024-10-03)
- Introduced PostFinance Pay payment method
- Updated documentation

## v2.0.41 (2024-07-10)

## Fixed
- Corrected language settings during redirection to ensure proper localization.

## v2.0.38 (2023-11-28)

### Fixed
- Defer webhook creation to plugin deployment to minimize calls

## v2.0.37 (2023-10-24)

### Fixed
- Enable configuration of payment method fix to speed up checkout

## v2.0.356(2023-09-28)

### Added
- Add debug logs to indicate timing of api calls

## v2.0.35 (2023-03-09)

### Fixed
- Removed unneeded code

## v2.0.34 (2023-01-23)

### Fixed
- Make the latest version of the plugin available on the marketplace

## v2.0.33 (2023-01-12)

### Fixed
- Improvement of the function updatePlentyPayment() to check the property *unaccountable* before updating property *updateOrderPaymentStatus*
- Improvement of the function updateInvoice() to check the property *unaccountable* before updating property *updateOrderPaymentStatus*

## v2.0.32 (2023-01-10)

### Fixed
- Rolling back webhook creation improvements

## v2.0.31 (2022-12-13)

### Added
- Further Improvement on WalleeServiceProviderHelper leading to more stable and faster response times by moving webhook creation into boot function
- Added header for API tracking
- Added French and Italian languages

## v2.0.30 (2022-11-29)

### Fixed
- Improvement on WalleeServiceProvider leading to more stable and faster response times

## v2.0.29 (2022-10-07)

### Fixed
- Adjust documentation (remove setup assistant)

## v2.0.28 (2022-09-14)

### Fixed
- fixed duplicate of unique line items

## v2.0.27 (2022-09-13)

### Fixed
- fixed duplicate of unique line items

## v2.0.26 (2022-09-01)

### Fixed
- fix empty line item attribute label (improved)

## v2.0.25 (2022-09-01)

### Fixed
- fix empty line item attribute label

## v2.0.24 (2022-08-19)

### Fixed
- fix for incorrect constant

## v2.0.23 (2022-08-18)

### Fixed
- fix for invoice capture not synchronising

## v2.0.22 (2022-07-12)

### Fixed
- translations for label

## v2.0.21 (2022-07-05)

### Fixed
- allow custom payment icons

## v2.0.20 (2021-06-21)

### Fixed
- SDK update

## v2.0.19 (2021-06-21)

### Fixed
- revert sdk update

## v2.0.17 (2021-06-21)

### Fixed
- Additional filter for orders, no longer than 3 months was added, so that IDs do not get duplicated.

## v2.0.16 (2021-02-26)

### Fixed
- Update documentation.

## v2.0.15 (2021-02-25)

### Fixed
- Update plugin.json.

## v2.0.14 (2021-02-16)

### Added
- Add setting to configure order statuses that allow to switch the payment method.

## v2.0.13 (2020-12-02)

### Fixed
- Allow longer line item names.

## v2.0.12 (2020-05-20)

### Fixed
- Fix translation key on payment failure page.

## v2.0.11 (2020-05-05)

### Fixed
- Fix a bug preventing the customer selecting a different payment method if the payment failed.

## v2.0.10 (2020-03-18)

### Fixed
- Prevent having multiple payments for one order.

## v2.0.9 (2020-02-10)

### Fixed
- Update SDK to latest version.
- Fix incorrect translation key.

## v2.0.8 (2019-12-05)

### Fixed
- Update SDK to latest version.

## v2.0.7 (2019-11-07)

### Fixed
- Fix bug in webhook processing.

## v2.0.6 (2019-09-05)

### Fixed
- Use the amounts in the order currency.

## v2.0.5 (2019-07-31)

### Added
- Set order item property values on line items.

## v2.0.4 (2019-07-04)

### Fixed
- Fix bug in line item calculation.

## v2.0.3 (2019-05-14)

### Fixed
- Fix refund processing.
- Ignore webhooks with links to non-existing entities.

## v2.0.2 (2019-04-18)

### Fixed
- Fix a bug leading to an error during refund.

## v2.0.1 (2019-04-08)

### Fixed
- Improve mapping of transaction states to payment status in plentymarkets store.

## v2.0.0 (2019-03-21)

### Added
- Allow customers to change payment method if a payment fails.
- Allow customers to download invoice document and packing slip from order confirmation page.

### Fixed
- Create order before redirecting customer to payment page.

## v1.0.23 (2019-03-01)

### Fixed
- Fix shipping tax calculation.

## v1.0.22 (2019-02-15)

### Fixed
- Fix shipping tax calculation.

## v1.0.21 (2019-02-15)

### Fixed
- Allow to refund partial amounts.
- Ensure correct transaction total.

## v1.0.20 (2019-01-16)

### Fixed
- Update state of refund payments.

## v1.0.19 (2018-12-12)

### Fixed
- Respect URL settings regarding trailing slashes.

## v1.0.18 (2018-12-07)

### Fixed
- Update logging levels.

## v1.0.17 (2018-11-30)

### Fixed
- Fix calculation of net basket amounts.

## v1.0.16 (2018-11-22)

### Fixed
- Fix line item price calculation.

## v1.0.15 (2018-11-07)

### Fixed
- Add logging to transaction failure controller.

## v1.0.14 (2018-10-23)

### Fixed
- Show reason for transaction failure to customer.

## v1.0.12 (2018-10-16)

### Fixed
- Create payment in plentymarkets for refunds.

## v1.0.11 (2018-10-15)

### Fixed
- Process notification through a cron job.

## v1.0.10 (2018-06-19)

### Fixed
- Fix bugs.

## v1.0.9 (2018-04-17)

### Fixed
- Add filter for invalid birthday values on addresses.
- Mark products as shippable.
- Pass the gender from plentymarkets.

## v1.0.8 (2018-04-16)

### Fixed
- Fix bugs.

## v1.0.7 (2018-03-08)

### Fixed
- Add compatibility to Ceres 2.4.0

## v1.0.6 (2018-01-30)

### Fixed
- Fix path of payment method images.

## v1.0.3 (2017-12-14)

### Fixed
- Add compatibility to Ceres 2.0.2

## v1.0.2 (2017-09-05)

### Added
- Updated Descriptions and Screenshots
- Updated URL for processing
