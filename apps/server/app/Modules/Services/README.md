# Services module (M13)

Partners (labs, pharmacies, nursing, physio, clinics, hospitals, insurers), their logins and price lists, service orders with lines and history, packages and plans with their purchases, members and benefit usages, and insurance claims (spec/02 section 14). WP-05 built the tables and plain models; the Actions come with WP-22 onward.

## What the database refuses (migrations 2026_12_14_001600 to 001620)

- A partner whose home area is not an upazila, an `areas_served` element that is not an upazila, deleting an area a partner serves, changing a partner's `kind`, a partner service changing partner or code.
- A partner user created revoked, changing partner or user, `revoked_at` changed once set; an active partner user without its active scoped `user_roles` row (role PU, scope partner) at COMMIT; revoking or deleting that mirror behind an active partner user; deleting an active partner user. Revoking the partner user revokes the mirror (R17).
- A service order created in any status but `requested`, a status move outside requested -> accepted | rejected | cancelled, accepted -> scheduled | in_progress | cancelled, scheduled -> in_progress | cancelled, in_progress -> completed; changing number, kind, person, orderer or partner; a second checkout; a checkout not for this order or this person; a consent of another person; a medicine order without consent; any DELETE or TRUNCATE.
- An order line for another partner's service, a medicine line on a non-medicine order, a line total that is not quantity x price. Order events are append-only.
- Benefits that are not `_count` (whole number >= 1) or `_bp` (0 to 10000) keys (R3).
- Purchases and subscriptions created other than `active`, moving outside active -> expired | refunded (purchase) or active -> expired | cancelled (subscription), changing who, what, the snapshot or the period; any DELETE or TRUNCATE.
- More active plan members than `plans.max_members`, a member added to a subscription that is not active, a member re-activated (a re-add is a new row).
- A benefit usage of a missing, inactive or out-of-period source (period read as [starts_on, ends_on) in Asia/Dhaka days), by someone who is not the purchaser or an active member, of a key not in the snapshot, past the bought count, twice for one live booking or one live (order, benefit); a usage in the future; changing its keys; `reversed_at` changed once set.
- An insurance claim to a partner that is not an insurer, for another person's booking or order, created other than `draft`, moving outside draft -> submitted -> approved | partly_approved | rejected, approved | partly_approved -> paid; changing the claim once submitted or the decision once decided.

## For the Actions

- Write with Eloquent (or format times with microseconds): the query builder drops them, which can put a revoke or removal before a `created_at` of the same second and trip the time CHECKs.
- Order of writes: make the purchase or subscription id first, create its checkout with that `purpose_id`, then insert the row (composite FKs). For a booking that uses a benefit: insert the usage with `booking_id` first, then set `bookings.entitlement_usage_id` (deferred FK, R20).
- A partner user and its scoped role are written in one transaction; revoke through `partner_users.revoked_at`, never on `user_roles` directly.
- The usage cap takes a row lock on the purchase or subscription (no-op UPDATE); keep these transactions short.
- Finance retention needs its own path later: purchases, subscriptions, members, usages, orders and claims refuse DELETE.
