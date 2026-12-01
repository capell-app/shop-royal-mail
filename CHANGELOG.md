# Changelog

## 1.x-dev

- When Stores share a Click & Drop account and two of them use the same order reference, the later order is sent under a reference qualified with a short code. Every reference sent to Royal Mail is now held unique across Stores by a database index, so a lost response is never matched to another Store's parcel.
- Operators can send an order to Royal Mail and check its dispatch from the order screen, alongside the label action, and each Store can set its own Click & Drop token, postage service and parcel. The order actions now show their translated labels instead of translation keys.
- Initial Shop Royal Mail package: creates Click & Drop orders for paid, shipped Shop orders without duplicates, and records the Shop dispatch with Royal Mail's tracking number once the parcel has shipped.
