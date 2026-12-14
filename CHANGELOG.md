# 1.0.0
- First version BuckarooPayment for Shopware 6.1

# 1.0.5
Added payment methods

* Ideal
* IdealProcessing
* Bancontact
* Creditcards
* AfterPay
* Sofort
* PayPal
* Bank Transfer

# 1.0.6
Added payment methods

* ApplePay
* Giropay
* KBC
* Sepa Direct Debit
* Payconiq

# 1.0.7
Added payment methods

* Giftcards
* Request To Pay

# 1.0.8
Updated refund tab

# 1.0.9
## Added
Stock reserve option
Invoices on paid status

## Added payment methods
* Creditcards Client Sided
* In3
* Eps
* Przelewy24
* Alipay

# 1.1.0
- BP-379 Compatibility with 6.3
- BP-309 Added payment fee (fixed amount) to all payment methods
- BP-201 Added payment method WeChatPay
- BP-204 Added payment method Trustly

# 1.1.1
- BP-206 Add payment method KlarnaKP

# 1.1.2
- BP-584 Multiple issues after code review
- BP-583 Add new bank to iDEAL payment method

# 1.1.3
- BP-643 Add payment method Billink

# 1.1.4
- BP-683 Add Klarna 'Pay' and 'PayInInstallments'

# 1.2.0
- BP-765 Update to Shopware 6.4 and test

# 1.2.1
- BP-817 Add payment method Belfius
- BP-906 Translation issue
in3 / fix country for guest mode
Modified error log in exception handler. The injected logger does not
Make it possible for Billink to enable bothe methods (B2B+B2C)
- BP-946 Add giftcard Huis & Tuin Cadeau (giftcard)
- BP-941 All plugins - PayPal (V2) cancellation returns to the homepage
- BP-945 Add payment method Billink Authorize/Capture
- BP-957 Make 'VAT number' field non-required (BILLINK)
- BP-970 Add CreditCard brand PostePay

# 1.2.2
#5 Edit order - impossible
- BP-985 Fix warnings

# 1.2.3
#6 Fix for partial payment issue with cancelled parts
#8 Version in composer.json is not updated
Fix composer stable
#6 Fix getOrderTransactionStatesNameFromAction function
#9 Fix for partial payment pushes issue
- BP-996 Add accept terms & conditions for Billink
- BP-1017 Choosing Postepay card uses VISA instead
FIX AfterPay. Country does not seem to be filled and therefor 
- BP-1020 Afterpay terms and condition with a address in Belgium is showing the terms for NL.
#12 Update AsyncPaymentHandler.php
- BP-452 Fix KBS title
- BP-1052 Afterpay refund from Shopware backend is showing a error.
- BP-1064 Wrong language errormessage in shopware checkout
- BP-1065 Use {% blocks %} to override
#15 Incorrect signature on partial payments
- BP-1020 Fix text
#16 Partial payments - order gets incorrectly cancelled
- BP-1088 Billink logo update

# 1.2.4
- BP-1146 Company name not filled at Billink
Update README.md
- BP-1163 remove case sensitive logos 

# 1.3.0
- BP-1189 New Sofort logo added
- BP-1193 Shopware 6 CSE tooltip
- BP-1172 Fix 'composer' warning
- BP-1236 Shopware 6 - incorrect amount for partial refunds
- BP-969 Add payment method PayPerEmail + Paylink (restore deleted config)
- BP-1333 In3 invalid request when ordering as company
- BP-1336 Unkown button in order buckaroo tab
- BP-1331 Empty cart at browser go back from payment
- BP-1340 User logout after payment cancel
- BP-1335 Applepay disables pay button without any message
- BP-1341 last partial refund doesn't update payment status to "Refunded"
- BP-1332 No validation message for payment fields in checkout
- BP-1330 TotalPrice not changeable
- BP-1339 invalid payments from admin order

# 1.3.1
- BP-1432 Plugin crashes for shopware 6.4.9.0
- BP-1433 Uncaught PHP Exception TypeError: "round(): Argument #1 ($num) must be of type int|float, string given"
- BP-1434 Fixing typeError inside _registerCheckoutSubmitButton (Thanks to @nielsVoogt)

# 1.3.2
- BP-1440 Add ideal issuers selectbox

# 1.3.3
- BP-1815 Add support for Shopware 6 version 6.4.13.0
- BP-1675 Add support for multiple sales channels (multi-store)
- BP-1726 iDEAL status message is not clear for consumers
- BP-1766 Add transaction label and refund label
- BP-1435 Change service version of Transfer payment method
- BP-1441 Option in plugin config to set SendMail and DueDate parameters for Transfer
- BP-1508 Update README file
[#57] Fix | Use sales channel URL instead of base url (Thank you @MelvinAchterhuis !)
- BP-1462 Apple Pay shows a error in the checkout "errorOccurred"  

# 1.4.0
- BP-1981 Add a option to switch on payperemail (in the backend only)
- BP-1896 Change gender selection for BNPL methods
- BP-1878 Update contribution guidelines
- BP-1480 "Please enter a valid value" error message improvement for iDEAL
- BP-1466 Add Support for Afterpay B2B
- BP-212 Add a PayPal Express button

# 1.5.0
Add support for Shopware 6 version 6.4.16.0
[#74] Update README.md versions change and extra notice.
- BP-1471 Remove 'Handelsbanken'
- BP-2004 Add payment method AfterPay (old) -> Digiaccept
- BP-1869 Rebranding Afterpay 
- BP-2057 Fix issue with the mailer function when installing the PostNL plugin (Thank you @daniel-memo-ict !)
# 1.5.1
[#82] Fix Afterpay old transaction only in test mode
# 1.6.0
Add support for Shopware 6 version 6.4.17.2
- BP-2112 Fix Klarna gender values
BP 2106 issue with redirect
- BP-2114 Afterpay (old) name mapping incorrect
- BP-2128 Dutch translation improvements
- BP-1982 Add a notification payment methods are in test mode
# 1.7.0
Add support for Shopware 6 version 6.4.19.0
- BP-2179 Fix custom products for Klarna
- BP-2106 Fix a issue with redirect URL's
- BP-2181 Fix uncaught PHP Exception TypeError for payment fee configuration
- BP-2291 Remove Request to Pay method
- BP-2241 Change the Billink rejected (690) message (more consumer friendly)
- BP-2322 Added validation on the 'Buckaroo Fee' input field
- BP-2331 Solve frontend issue on the checkout page
# 2.0.0
Compatible from Shopware 6.5.0 up to 6.5.1.1
- BP-1473 Important changes code changes
- BP-1474 Recommanded Changes
- BP-1475 Optional Changes
- BP-1570 Pipeline Changes
- BP-1860 Use the Buckaroo PHP SDK
- BP-2161 Refactor Apple Pay
- BP-2573 Allow invoice pushes that have missing additional parameter orderId
- BP-2164 Solve an issue related to cookie_samesite (use session)
- BP-2341 Update the checkout with the newest payment method logo's
- BP-2342 Make sure phone number is 'pre-filled' when already filled in
- BP-2162 Refactor CheckoutHelper
- BP-2326 Add PayPal Seller Protection
- BP-2386 Add iDEAL issuer "YourSafe"
- BP-2563 Solve an issue with creating refunds with Credit Cards(redirect)
- BP-2562 User is not redirected to Payment section after rejected/failed iDEAL order
- BP-2613 Solve admin and payment process issue/error for specific merchant
- BP-2483 Live credit card transactions are not refundable
- BP-2658 Cannot create a partial refund with Afterpay

# 2.1.0
Compatible from Shopware 6.5.0 up to 6.5.5.2
- BP-2675 Add payment method: PayByBank
- BP-2795 Add payment method: iDEAL QR
- BP-2847 Add payment method In3 (V3 API)
- BP-2884 Add iDEAL issuer N26
- BP-2921 Add iDEAL issuer Nationale Nederlanden
- BP-2907 iDEAL issuer logo and name change into "Van Lanschot Kempen"
- BP-2678 Rename Creditcards into Cards
- BP-2904 Pay the remaining group transaction amount with iDEAL, Bancontact and Credit cards
- BP-2966 Show the correct software/platform version in the software header of the requests
- BP-2663 Fix: Mask some field input when saved
- BP-2841 Fix: PayByBank visual improvements
- BP-2944 Fix: Cannot partially refund group transactions
- BP-2937 Fix: Buckaroo Subscription orders are not visible in the consumer's account
- BP-2956 Fix: Plugin settings page does not have a proper browser title

# 2.2.0
Compatible from Shopware 6.5.0 up to 6.5.6.1
- BP-3014 Add payment method MB WAY
- BP-2983 Add payment method Multibanco
- BP-3019 Add separate authorize capture flow for Riverty | Afterpay
- BP-2991 For In3 (V3) set the iDEAL In3 logo as the default
- BP-3029 Remove BIC/IBAN fields for Giropay
- BP-3048 Payment fee bug with Klarna KP
- BP-3054 In3 (V3) set a new default for the frontend label
- BP-3019 Set payment to status authorize for authorizations
- BP-3019 Fix flow settings label
- BP-3116 Fix a "div" that is opened and never closed
- BP-3122 Change and improve the Riverty/AfterPay rejection message
- BP-3145 Add a option to not show the iDEAL issuers selection in the checkout (preparation for iDEAL 2.0)
- BP-3168 Enabling and Disabling the "Show Issuer Selection" config hides another config
- BP-3166 Buckaroo payment fee is not present in the Admin Refund menu

# 2.2.1
- BP-3393 - Fix for the separate authorize/capture flow for Riverty which could set incorrect attempts to processing.

# 2.3.0
- Add support for Shopware 6.5.8.10
- BP-3558 Add support for Shopware 6.6.3.0
- BP-3401 Improve the plugin user interface with a payment method overview.
- BP-3470 Add payment method: Knaken Settle.
- BP-3348 Resize payment method logo’s for better readabillity.
- BP-3383 Add Riverty Strong Customer Authentication setting (SCA).
- BP-3393 Add additional order status setting for authorized Riverty transactions.
- BP-3321 Change new required fields for Riverty specificly for Germany.
- BP-3336 Update the consumer financial warning text for BNPL methods.
- BP-3362 Display additional product information in the Buckaroo Payment tab.
- BP-3400 Minor iDEAL adjustments/improvements (plugin configuration).
- BP-3437 Add product image URL's for Riverty transactions.
- BP-3515 Remove the logo selection for iDEAL In3.
- BP-3444 Merge iDEAL collecting and processing as one single payment method with additional configuration.
- BP-3418 Fix: iDEAL without issuer is not sending ContinueOnIncomplete.
- BP-3376 Fix: Riverty refund with custom amount is not working.
- BP-3330 Fix: No description send for refund requests.
- BP-3288 Fix: Refund issue with the tax amount.
- BP-3466 Fix: Full order amount discount (Promotions) makes it unable to place the order.
- BP-3565 Fix: Riverty TOC URL's are showing a error 404 in some cases.
- BP-3534 Fix: Apple Pay button is not always clickable for specific merchant.
- BP-3614 Fix: Manual capture is not always working for Klarna (authorize/capture).

# 2.3.1
- Minor fixes

# 2.4.0

- Add support for Shopware 6.6.6.0
- Add support for Shopware 6.5.8.14
- BP-3629 Add payment method: Blik
- BP-3490 Add a Bancontact option to let consumer fill in card information in the Shopware checkout instead of the Buckaroo hosted payment page.
- BP-3629 Adjust the default Riverty | Afterpay name just to Riverty
- BP-3711 Adjust the Riverty | Afterpay logo to the new Riverty logo
- BP-3637 Fix Javascript error: Plugin "BuckarooPaymentValidateSubmit" is already registered
- BP-3785 Remove payment method Giropay (discontinued)

# 2.5.0

- BP-3911 Add support for Shopware 6.6.8.2
- BP-3850 Add support for Shopware 6.6.7.0 & 6.6.7.1
- BP-4015 Added support for EUR currency in Przelewy24.
- BP-3877 Enhanced Security for Cards (with Cliënt Side Encryption): ensuring a safer checkout experience.
- BP-3888 Improved Security for Bancontact (with Cliënt Side Encryption): ensuring a safer checkout experience.
- BP-4016 Remove the payment method Sofort (Discontinued).
- BP-4017 Updated the bank transfer logo to a globally recognized version.
- BP-3594 Resolved an extension conflict with the Wexo DHLShipping module regarding Riverty and B2B orders.
- BP-3868 Resolved an issue where canceling an iDEAL transaction could result in an error page.
- BP-3893 Resolved an issue with the PayPal Express button that was sometimes not displayed (in the cart page).
- BP-3906 Resolved an error: The selected payment method does not exist.
- BP-3910 Resolved an error: Plugin "BuckarooPaymentValidateSubmit" is already registered.
- BP-3799 Resolve an issue with PayPal orders that contain a “+” sign and can’t process the PUSH correctly.
- BP-3893 Resolve an issue where the PayPal Express button occasionally failed to appear on the product page.
- BP-3985 Resolve an issue with Klarna KP and refunds that triggered an error when “Automatically Pay Reservation” was enabled in the Plaza.
- BP-3886 iDEAL cancellation can result into a error page.
- BP-3985 Resolved an issue where Klarna refunds from Shopware displayed an error when Automatic Capture was enabled in the Buckaroo Plaza.

# 2.6.0

- BP-3998 Add support for Shopware 6.6.9.0
- BP-4148 Add transaction key to custom fields.
- BP-4148 Add a setting that orders are closed automatically when failed/cancelled.
- BP-4150 Implement better support for displaying error messages for headless implementations.
- BP-3807 Add iDEAL fast checkout button.
- BP-4943 Resolve error message: Plugin “BuckarooPaymentValidateSubmit” is already registered.

# 2.7.0

- BP-4208 Rebranding for “Knaken Settle” into “goSettle”.
- BP-4204 Fix: The setting that automatically closes orders when they fail or are canceled has no effect on status 890.

# 2.8.0

- BP-4232 Use a more generic "PayByBank" logo.
- BP-4257 Adjust payment method names, to not contain the prefix "Buckaroo" anymore.
- BP-4273 Added setting to auto-cancel order and delivery status on failed transactions.
- BP-4191 Replace "Cards (CSE)" with "Cards Hosted Fields".
- BP-4203 Removed “Test” option for iDEAL QR (since there is no sandbox anymore).
- BP-4312 Added the parameter “ConsumerEmail” for Trustly payments.
- BP-4221 Fix: iDEAL Fast Checkout shipping cost issue.
- BP-4227 Fix: Error “An error occurred while processing your payment” for iDEAL Fast Checkout.

# 2.8.1

- BP-4317 Fix: PayPal Express sending wrong amount and add option for Apple Pay redirect to Buckaroo hosted payment.
- BP-4245 Fix: iDEAL Fast Checkout does not always work with guest orders.
- BP-4272: Fix: Missing ConsumerEmail parameter when using Trustly payment method.
- BP-4297 Fix: Clicking multiple times on the “Place order button for Riverty” can result in a page with errors.
- BP-4328 Fix: Updating the Buckaroo plugin results into a internal server error.

# 2.8.2

- BP-4399 Fix: Riverty transaction key sometimes missing via Shopware API.
- BP-4259 Fix: Prevent expired push from overwriting successful payment status.
- BP-4399 Fix: "Can't ship to this location" error on some PayPal Express attempts.

# 2.9.0 

- BP-4387 When "Cards" (Hosted Fields) is selected other payment methods are not selectable in the dropdown.
- BP-4316 Add support for Shopware 6.6.10.x.
- BP-4484 Billink V2 Shopware support.
- BP-4423 Fix: In3, null check bypassed due to early initialization with empty string.

# 2.9.1

- BP-4426-Refactor-Shopware-6-Frontend
- BP-4495 (Migration Fix)

# 3.0.0

- BP-4373 Add compatibility with Shopware version 6.7.2.2.
- BP-4542 Rename “iDEAL In3” back to “In3”.
- BP-5011 Enable Plaza captures to correctly reflect back in Shopware.
- BP-5006 Improve Buckaroo Hosted Fields.
- BP-4509 Improve transaction processing time.
- BP-4574 Fix issue where input fields were missing for certain payment methods in SW 6.7.
- BP-4584 Fix missing consumer financial warning for BNPL methods in SW 6.7.
- BP-4586 Fix order placement failure for Riverty with authorize/capture flow in SW 6.7.
- BP-4588 Remove unwanted system text for payment methods without input fields.
- BP-4594 Fix In3 TypeError and add fallback for additionalAddressLine2 (#317).
- BP-5016 Fix error when In3 transactions include a configured payment fee.
- BP-5015 Fix issue where payment fees were not always included in total price.
- BP-5014 Fix “CHECKOUT__PAYMENT_TOKEN_INVALIDATED” error after PayPerEmail completion.
- BP-5009 Fix no checkout error is displayed for failed orders.
- BP-5007 Fix issue where COC number and company name were incorrectly displayed on private In3 orders.
- BP-5005 Fix issue where payment push failed due to missing or invalid URL configuration.
- BP-4615 Resolve an display issue with credit card logo’s.

# 3.1.0

- BP-5093 Add support for Shopware 6.7.4.0
- BP-5071 Add support for Shopware 6.7.3.1
- BP-4601 Add payment method: Twint
- BP-5001 Add payment method: Bizum
- BP-5000 Add payment method: Swish
- BP-5117 Enable capture for Riverty
- BP-4526 Send customer e-mail address for intersolve gift card transactions for refund purposes when losing the physical giftcard
- BP-5017 Resolve: issue with Riverty order placement with Shopware 6.7.3.1
- BP-5073 Resolve: Apple Pay layout issue on the confirmation page
- BP-5002 Resolve: rounding issue when getting Shopware product data for BNPL methods
- BP-5078 Resolve: issue with parsed TAX amount to Riverty (new API)
- BP-5082 Resolve: Payment fee percentage is displayed as fixed fee in the checkout.
- BP-5084 Resolve: Currency symbol mismatch between checkout total and payment method display (SEK, CHF)
- BP-5044 Resolve: Migration failure in Buckaroo Plugin due to the removal of Sofort.

# 3.2.0

- BP-5305 Add support for Shopware 6.7.6.0
- BP-5251 Add support for Shopware 6.7.5.1
- BP-5313 Update “iDEAL” to the co-branded “iDEAL | Wero” names and logo’s
- BP-5352 Add payment method: Wero (BE, DE, FR)
- BP-5198 Removed the separate authorize/capture flow for Billink
- BP-5117 Fixed an issue with the capture button in the Shopware 6 admin
- BP-5144 Fixed incorrect alignment of the Bizum payment method logo in Safari
- BP-5143 Fixed Apple Pay button visibility in redirect mode so it only appears on supported Apple devices
- BP-5189 Fixed an In3 discount validation error when using Shopware promotion codes
- BP-5079 Fixed an issue where Riverty (legacy gateway) product lines were sent with 0% VAT
- BP-5101 Fixed incorrect percentage fee calculation after a failed order in Shopware
- BP-5115 Fixed an issue preventing switching payment methods after selecting Bancontact in Shopware 6.7.4
- BP-5220 Fixed an issue where not all active payment method logos were visible in the footer on Shopware 6 pages
- BP-5350 Shopware 6 | Add Comprehensive Unit and Integration Test Suite for Shopware Buckaroo Payment Gateway Plugin

# 3.2.1

- BTI-615 Fix: Multi-domain configuration causing issues with the redirect URL's for successful and cancelled transactions.
- BTI-620 Fix: Order status issue with multi-domain redirect.

# 3.2.2

- Fix: OAuth token requests now use the correct storefront base URL including language prefix (e.g. /en) when using shop.com/en-style domains.

# 3.2.3

- Fix: Session/token loss on payment cancel for multiple storefronts with different domains. Cancel URL now uses the order's sales channel domain (same approach as push URL).
- Fix: SalesChannelContextServiceDecorator now uses context token from URL on payment return routes (buckaroo/cancel, checkout/finish, /payment/) to restore session when cookies are not sent.
- Fix: PaymentContextRestoreSubscriber runs earlier (priority 5) to restore context before Shopware resolves the sales channel.
- Fix: PaymentReturnContextSubscriber now appends context token to all storefront redirects (checkout, account), not just checkout/finish.
- Added: PaymentContextCookieSubscriber to explicitly set sw-context-token cookie when restored from URL, enabling use of cookie_samesite: lax without requiring null.

# 3.2.4

- BTI-684 Fix: Payment finalize token replay causes error after successful async payment (Wero/mobile) #405

# 3.3.0

- BTI-554 Add payment method: Klarna (MOR).
- BTI-729 Add payment method: Google Pay.
- BTI-653 Adjust default value for payment method titles and subtitles.
- BTI-730 Move Apple Pay GUID settings from the general settings to the specific Apple Pay settings.
- BTI-640 Remove API version setting for In3 payment method (force V3 since V2 is discontinued).
- BTI-754 Add code block tag to (prevent it to be overwritten).
- BTI-641 Fix: B2C/B2B transactions handling improvement for In3.
- BTI-642 Fix: B2C/B2B transactions handling improvement for Riverty.
- BTI-643 Fix: B2C/B2B transactions handling improvement for Billink.
- BTI-159 Fix: Riverty (OLD) Product Lines are sent with 0% VAT.
- BTI-160 Fix: Billink payment fails with “wrong BTW value” after updating to plugin v3.1.0.
- BTI-820 Fix: Ensure Shopware Administration Build Compatibility for Versions < 6.7 and ≥ 6.7.
- BTI-700 Fix: Payment fee is still charged for methods without a payment fee configuration when switching methods. 

# 3.3.1

- BTI-863 Fix issue where _registerCheckoutSubmitButton cancels default event listeners.
- BTI-854 Fix Klarna (MOR) capture error caused by missing "DataRequestKey" parameter.
- BTI-865 Fix issue where redirect to the success page does not occur for specific merchant setups.
- BTI-864 Fix Buckaroo fee configuration is sending a wrong value for Billink transaction attempts

# 3.3.2

- BTI-883 Add “Capture on shipment” setting for Klarna (MoR).
- BTI-882 Fix: Small typo for “MB Way” by adding a space in the backend name.

# 3.4.0 

- BTI-901 Add support for Shopware 6.7.9.1 & 6.6.10.16
- BTI-776 Add support for native refunds.
- BTI-906 Rest API support for the “Capture on shipment” setting for Klarna (MoR).

# 3.5.0 

- BTI-1391 Add support for Shopware 6.7.13.1 & 6.6.10.23.
- BTI-1374 Added support for Shopware 6.7.13.
- BTI-1230 Added support for Shopware 6.7.12.
- BTI-1149 Added a general language setting for the payment gateway, so the checkout language can be set centrally instead of per payment method.
- BTI-1060 Added sandbox environment support for PayPal Express.
- BTI-1133 Added Apple Pay support for all web browsers instead of Safari only.
- BTI-1134 Added support for Klarna (MoR) cancellations triggered from Shopware.
- BTI-1176 Removed the optional customer fields for Billink in the checkout, reducing the number of steps for the consumer.
- BTI-1258 Improved the design of the iDEAL | Wero Fast Checkout button so it matches the rest of the storefront.
- BTI-1384 Add automated compatibility testing against Shopware versions.
- BTI-1288 Updated the README.md file.
- BTI-1340 We’ve removed the payment method GoSettle (discontinued).
- BTI-970 Fixed Apple Pay not being visible in the checkout for a specific merchant configuration.
- BTI-1046 Fixed Credit Card Hosted Fields not being editable during checkout on Shopware 6.5.
- BTI-1069 Fixed the culture in the transaction request always being sent as en-GB instead of the actual checkout language.
- BTI-1256 Fixed inconsistent express checkout button heights across the storefront pages.
- BTI-1257 Fixed the Apple Pay express button always being displayed on the checkout page, even when it should be hidden.
- BTI-1365 Fixed the Auto Capture and Capture on Shipment settings causing incorrect capture and refund handling for KlarnaKP.

# 3.6.0

- BTI-1508 Add support for Shopware 6.7.14.2.
- BTI-1588 Update to use PHP SDK v1.24.6 for the plugin.
- BTI-1518 Add "Show Google Pay button on checkout page" setting.
- BTI-1450 Declare the 15 buckaroo_transaction fields on the entity.
- BTI-1420 Fixed checking iDEAL transactions without invoice number and amount after updating to v3.5.0 for a specific merchant.
- BTI-1589 Fixed a null type issue in the request resolver for subscriptions.
- BTI-1452 Pass the context down instead of using Context::createDefaultContext().
- BTI-1426 Removed the date of birth field and financial warning for Klarna (KP).
- BTI-1451 Set the secure flag on the payment context cookie.
- BTI-1448 Read webhook and payment data from the Request instead of superglobals.
- BTI-1425 Restyled the default Hosted Fields styling to be more in line with Shopware's default styling.
- BTI-1449 Removed session access from the payment handlers.
- BTI-1582 Security improvement.
- BTI-1424 Resolved static code analysis warnings.

# 3.7.0

- BTI-1621 Security update.
- BTI-1622 Fixed an uncaught crash caused by the browserslist resolution.
- BTI-1624 Improved the handling of the session token on the payment return.
- BTI-1625 Pushes that were already processed for the same transaction and status are no longer processed again.
- BTI-1626 The payment return page now validates the Buckaroo signature before updating the payment status.
- BTI-1669 Improved the push validation.
- BTI-1670 Payment methods without a configured environment are no longer processed, and test pushes are rejected for live payment methods.
- BTI-1671 Added ACL privileges to the Buckaroo admin API routes.
- BTI-1675 Fixed Riverty orders not being captured on shipment.

# 3.8.0

## Added / Improved

- BTI-1453 Installer file operations now use the system temp directory, for better support of clustered and read-only environments.
- BTI-1455 Faster plugin installation and updates by loading payment method icons in a single query.
- BTI-1627 Improved logging of push messages.
- BTI-1881 Improved processing of push messages.
- BTI-1883 Improved handling of duplicate push messages.
- BTI-1936 General security improvements.
- BTI-1955 Code quality improvements.

## Fixed

- BTI-1592 Fixed Apple Pay, Google Pay and PayPal express checkout buttons being shown when the payment method itself is disabled.
- BTI-1699 Fixed PHP 8.4 deprecation notices and a PHPStan error.
- BTI-1856 Fixed PHP 8.2+ deprecation notices on the product, cart and checkout pages.
- BTI-1857 Fixed bin/console dal:validate failing on the Buckaroo transaction entity definition.
- BTI-1858 Fixed the Advanced Configuration and Language fields showing no label in the plugin settings in the Administration.
- BTI-1934 Fixed push messages not reaching Shopware in headless setups (sales channels of type API).
- BTI-1953 Fixed Klarna (MoR) capture failing.

# 3.8.1

## Fixed

- BTI-2060 Fixed customers being logged out with an empty cart after returning from the payment page when customers are bound to a sales channel.

# 3.8.2

## Fixed

- BTI-2219 Fixed subscription invoice pushes being rejected ("no push mutation type or transaction type"), which stopped recurring subscription orders from being created and marked as paid.

# 3.9.0

## Added / Improved

- BTI-1826 Bancontact card details can be entered in the checkout with Hosted Fields, using the Client ID and Client Secret of "Cards (Hosted Fields)". This replaces client-side encryption. When disabled, customers are redirected to Buckaroo.
- BTI-1837 Redesigned the plugin settings: a payment method overview with a Live / Test / Off control per method, labels and help texts in line with the Magento 2 and WooCommerce plugins, switches for on/off settings, an on/off switch for every express checkout button, and settings without effect removed. Per sales channel, the settings show and can restore the values inherited from All Sales Channels. Existing settings are converted.
- BTI-1887 / BTI-1888 Improved validation of incoming request data for pushes, captures, refunds and Apple Pay.
- BTI-1893 The notice on orders paid on the Buckaroo test environment now follows the latest payment of the order, on all supported Shopware versions.
- BTI-1894 Express checkout orders are recalculated and checked (prices, rules, payment and shipping method) right before the order is created.
- BTI-1895 A Buckaroo payment method that is not available under the plugin settings, such as outside its minimum or maximum order amount, can no longer be used to place an order, also through the Store API and express checkout.
- BTI-1987 Minimum and maximum order amount for every payment method, per sales channel. A payment method is only offered when the order amount (including VAT and shipping) is within the range, on the checkout page, when the payment method of an order is changed and in the Store API. Without values nothing changes.
- BTI-1988 Apple Pay express button settings: choose the colour (Black, White or White outline) and text of the button, with a live preview in the plugin settings. The defaults keep the button as it was (Black, Plain).
- BTI-1989 Google Pay express button settings: choose the colour (Black or White) and text of the button, with a live preview in the plugin settings. The button text is shown in the language of the storefront, also in the preview. The defaults keep the button as it was (Black, "Buy with"); the former "Default" colour is converted to Black, which looks the same.
- BTI-1990 PayPal Express button settings: choose the colour, shape and text of the button, with a live preview in the plugin settings.
- BTI-2193 Updated the Pay By Bank logo.
- BTI-2223 The Live/Test/Off switch on the payment method cards in the plugin settings is now centered, with a "Configure" link below it instead of a settings icon next to it. In French, "Off" is now "Inactif".

## Fixed

- BTI-1837 Fixed "Order status after payment" set to Done leaving paid orders In progress.
- BTI-1909 Fixed Hosted Fields, iDEAL and Riverty settings of a sales channel not being used for its orders.
- BTI-1938 Fixed PayPerEmail payment links expiring the same day when "Due date (in days)" is empty or 0.
- BTI-1939 Removed the Billink setting "Create invoice after shipment", which had no effect. The invoice is still created right after a successful Billink payment.
- BTI-2015 Fixed the PayPal order id being sent for PayPal payments other than PayPal Express, the cancel URL of headless sales channels, and the shipping address of the order delivery not being loaded for payment requests.
- BTI-2061 Fixed settings that depend on a switch, such as the PayPal Express button settings, not appearing in Shopware 6.5 when the switch is turned on, until the settings were saved.
- BTI-2062 Fixed the PayPal Express, Apple Pay, Google Pay and iDEAL | Wero Fast Checkout buttons missing on product pages without a layout in Shopware 6.5 (since 3.5.0).
- BTI-2123 Fixed a console error on the Buckaroo Payment tab of orders without custom fields (e.g. iDEAL orders). The tab now sets up the Klarna and pay link options for these orders too.
- BTI-2152 Fixed the plugin settings on newer Shopware versions: dropdown labels shown twice on Shopware 6.7.4, and missing help texts, misaligned switch help icons and uneven spacing between settings on Shopware 6.7.5 and newer, and links to Buckaroo Plaza in help texts opening in the same tab. These links are now shown below the Store key, Secret key, Hosted Fields and Google Pay settings and open in a new tab.
- BTI-2124 The request that loads the Buckaroo transactions of an order now returns a 404 JSON error with a "missing order id" message instead of a server error when no order id is sent, like the other Buckaroo order actions.
- BTI-2204 Fixed iDEAL | Wero Fast Checkout orders not taking over the contact and address details sent by iDEAL.
- BTI-2227 Fixed customers being logged out after the payment return and in the express checkout when customer accounts are bound to a sales channel.
- BTI-2294 Klarna Pay Later refunds from the Administration now send the captured order lines.
- BTI-2296 Fixed refunds of payments made with more than one method (e.g. a gift card and iDEAL) not all being counted in the refunded amount.
- Fixed refunds from the Administration being refused for orders with a discount or promotion.
- Fixed error messages of refund, capture, pay link and Klarna actions in the Administration showing a translation key instead of a text.
- Fixed the Submit button and Cancel link of the card and Bancontact payment forms not being translated.
- Fixed the Capture button on the Buckaroo Payment tab missing when the Administration content language is not the system language.
- Fixed PayPerEmail being shown as "Belfius": the default title is now "PayPerEmail", and shops that kept the old default are updated.

## Removed

- BTI-2010 Removed the payment method Payconiq (discontinued). On update, Payconiq is deactivated and removed from all sales channels, and its settings are deleted. Existing Payconiq orders stay available in the Administration.
