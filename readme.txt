=== GoRoute Shipping for Australia Post ===
Contributors: goroute
Tags: australia post, mypost business, shipping labels, woocommerce shipping, tracking
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Australia Post for WooCommerce: live MyPost Business rates at checkout, labels for every order, tracking in the customer's email, and pickups.

== Description ==

GoRoute Shipping for Australia Post connects your WooCommerce store to your own MyPost Business account. Your customers see live Australia Post prices at checkout, you print labels without leaving WordPress, and the tracking number reaches the customer by itself.

GoRoute is an Australia Post eCommerce partner. You sign in to MyPost Business with Australia Post's own sign-in: there are no API keys to copy, and postage is charged to your MyPost Business account at your own rates.

= What it does =

* **Live rates at checkout.** Parcel Post and Express Post at your MyPost Business prices, for your own box or an Australia Post flat-rate satchel or box. Add a handling fee if you like. If Australia Post is slow to answer, checkout shows your zone's other rates and never stops a sale.
* **Labels for every order.** One click on the order, in bulk from the Orders list, or automatically when an order is paid (off until you switch it on). A label is never bought twice for the same order.
* **Tracking.** The tracking number and link go on the order, in the customer's Completed email and on their My Account page, and the delivery status is refreshed for you.
* **Parcel Post only, where it must be.** Products in a shipping class you choose (loose lithium batteries, say) are never offered Express Post.
* **Pickups.** Book an Australia Post pickup for the parcels you have labelled, today or the next business day.
* **Works with the block checkout and High-Performance Order Storage.**

= Plans =

* **Free:** 10 labels a month, with every feature.
* **Unlimited:** US$7 a month for unlimited labels, billed by GoRoute. Upgrade, change or cancel from GoRoute Shipping → Plan.

Postage is never charged by GoRoute: Australia Post charges it to your MyPost Business account.

= Set-up in four steps =

1. Connect your GoRoute account (create one free in the same step).
2. Sign in to MyPost Business.
3. Enter the address you send from.
4. Choose your packaging, a default parcel weight and the services to offer at checkout, then add "Australia Post (GoRoute)" to your Australia shipping zone.

== External services ==

This plugin relies on external services to work. It sends nothing until you connect it in step 1.

**GoRoute** (https://goroute.ai), the service that talks to Australia Post for your store.

* Connecting: your store's address and name go to GoRoute's consent page, where you approve the connection; GoRoute returns an API key to your store.
* Checkout rates: the destination postcode, the parcel's weight and size, and your packaging choice, each time a customer's cart needs a shipping price.
* Labels, tracking and pickups: the order's delivery name, address, phone or email and the parcel's details, when a label is created or a pickup is booked; tracking is read back for orders with a label.
* Plan: the number of labels used this month, and a link to GoRoute's checkout when you upgrade.
* Terms: https://goroute.ai/terms.html · Privacy: https://goroute.ai/privacy.html

**Australia Post** (https://auspost.com.au), through GoRoute: rates, labels, tracking and pickups on your MyPost Business account. You sign in to MyPost Business on Australia Post's own page. Terms: https://auspost.com.au/terms-conditions · Privacy: https://auspost.com.au/privacy

**Stripe** (https://stripe.com), only if you upgrade to Unlimited: GoRoute's checkout and billing pages are hosted by Stripe. Terms: https://stripe.com/legal/ssa · Privacy: https://stripe.com/privacy

== Frequently Asked Questions ==

= Do I need a MyPost Business account? =

Yes. It is free from Australia Post. Labels are bought on it, at your rates.

= Do I need a GoRoute account? =

Yes, and you can create it free while connecting. The Free plan includes 10 labels a month.

= Does it ship internationally? =

Not yet: this version prices and labels parcels within Australia. International shipping is planned.

= Can some products go by Parcel Post only? =

Yes. Give those products a WooCommerce shipping class (for example "Batteries") and tick it under Set-up → Parcel Post only. A cart holding one of them is offered Parcel Post only, and its label is bought as Parcel Post. Australia Post carries loose lithium batteries and other dangerous goods by road only, never by Express Post; those parcels still need its "Road Transport Only" label and are lodged over the counter.

= What if a product has no weight? =

The default parcel weight you set in step 4 is used, and you can change the weight on any order before buying its label.

= Will it charge my customers twice for shipping? =

No. The plugin only prices shipping; your customer pays you at checkout, and Australia Post charges postage to your MyPost Business account when a label is bought.

== Screenshots ==

1. Set-up: connect GoRoute and MyPost Business.
2. Live Australia Post rates at checkout.
3. The label box on an order, with tracking.
4. Bulk labels from the Orders list.
5. Booking a pickup.
6. The Plan page.

== Changelog ==

= 1.0.3 =
* "Parcel Post only" in Set-up: tick a shipping class (for example "Batteries") and its products are offered Parcel Post only at checkout, never Express Post, and their labels are bought as Parcel Post. For goods Australia Post carries by road only, such as loose lithium batteries.

= 1.0.2 =
* WooCommerce → Status → Logs now has a "goroute-shipping" log: each price Australia Post returns at checkout, why a cart got no Australia Post rate, and any call to GoRoute that failed, with its reason.
* An unexpected error while pricing a cart never interrupts the checkout: the zone's other shipping methods are shown and the error is logged.

= 1.0.1 =
* A store name with an ampersand or quote shows correctly on GoRoute's connection page and on Australia Post's sign-in.

= 1.0.0 =
* First release: live MyPost Business rates, labels (single, bulk and automatic), tracking in emails and My Account, pickups, Free and Unlimited plans.

== Upgrade Notice ==

= 1.0.3 =
Send chosen products (loose lithium batteries, say) by Parcel Post only: Set-up → Parcel Post only.

= 1.0.2 =
Adds a "goroute-shipping" log in WooCommerce → Status → Logs, so a missing checkout rate shows its reason.

= 1.0.0 =
First release.
