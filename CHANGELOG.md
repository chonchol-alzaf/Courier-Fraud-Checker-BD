# Changelog

## v1.3.2 - 2026-12-12

- Steadfast fraud check: reads the reply Steadfast sends since September 2026
  (`delivery_ratio`, `cancellation_ratio`, `volume_range`, `volume_band`, with
  `delivered_count` / `cancelled_count` null for most accounts). Without counts the
  result is `data_type: rating` with `success_rate`, `cancel_rate`, `risk_level`,
  `volume_range` and `volume_band`, and stays out of `totalSummary` like Pathao's.
  Before, every lookup ended in "Unexpected response from the courier".
- Steadfast fraud check: HTTP 429 (the account's fraud-search quota) is reported as
  "Steadfast search limit reached for this account."
- CarryBee fraud check: HTTP 404 (a phone CarryBee has never delivered to) is 0 parcels,
  not an error. The parsing moved to `CarryBeeService::statsFromResponse()`.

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
