# Changelog

## v1.3.4 - 2026-12-24

- Pathao parcel: `item_description` is sent when the caller gives one. Before, it was dropped.

## v1.3.3 - 2026-12-17

- Fraud check tokens (Pathao, RedX, CarryBee): when a token expires, one request logs
  in and the others wait for its token (up to 6 seconds), instead of all logging in at once.
- Fraud check: a courier that times out or cannot be reached is no longer asked a second
  time; only a rejected token is retried.
- Pathao and RedX fraud check: every request gets 3 seconds to connect and 5 to answer.
  Pathao's lookup had no limit (Laravel's 30 second default).

## v1.3.2 - 2026-12-16

- CarryBee fraud check: the lookup and login share a short budget (5 seconds to
  connect, 10 to answer), because callers may hold database locks meanwhile.
- CarryBee fraud check: a reply without both counts is now an error. Before, it was
  read as 0 parcels (new customer).
- CarryBee fraud check: the new `/customers/fraud-check?phone=` path (the old path
  answers 400), and 404 "Customer not found" means no history, not a failure.
- Pathao parcel: auth tokens scoped per account and refreshed once on rejection.

## v1.3.1 - 2026-12-01

- Steadfast fraud check: all requests of one check share a 10 second budget
  (5 seconds to connect), because callers may hold database locks meanwhile.
- Steadfast fraud check: a refused login, an HTML page or any reply without both
  counts is now an error. Before, it was read as 0 parcels (new customer) and cached.

## v1.3.0 - 2026-11-24

- Pathao: `storeList()` returns every merchant store (all pages) in the same
  row shape as CarryBee's (`store_id`, `name`, `is_active`, `is_approved`, ...).
  Pathao has no separate approval flag, so `is_approved` mirrors `is_active`.
  Consumers use it to sync pending store approvals.

## v1.1.2 - 2026-11-18

- Redx: parcels still in transit are no longer counted as returned. `total` and
  `success_rate` cover delivered and returned parcels only; the response now also
  carries `booked` (Redx's full count), `in_transit`, `return_source`
  (`reported` from Redx's return figure, or `assumed` when none was sent) and
  `customer_segment`. Previously a customer with several parcels on the way
  showed a low success rate and could be rejected by a consumer's risk scoring.
- Courier result cache keys are versioned (`courier:v2:...`) so results computed
  with the old counting are not served after upgrading.
- PHPUnit added as a dev dependency with unit tests for the Redx parser
  (`composer test`).
