# Comparison validation fixture

`ComparisonRecord.dcm.xml.tpl` defines a generic model with an assigned BIGINT identifier and a string name. Tests generate its entity, query, and repository bases through `build`. The BIGINT filter accepts individual `int|string` values, so a heterogeneous list such as `[1, '2']` reaches the shared homogeneity check rather than failing a generated per-member type guard first.

`ComparisonRecordQuery.php.tpl` is handwritten concrete test behavior. It exposes named-group boundaries and Doctrine's native parameter collection for state assertions. Its `filterBySharedId()` method submits operands directly to the shared comparison boundary for cases a generated member guard would reject earlier. It does not override generated filters or implement validation.

The independently seeded IDs are 1, 2, 10, and 20. Their names and expected result lists distinguish outer predicates, OR terms, and percent/underscore pattern matches. Tests check that rejected filters leave existing bindings and predicates intact, do not consume parameter numbers, and permit execution, counting, cloning, valid subsequent filters, group replacement, and clearing. Valid numeric strings remain string patterns; numeric operands are rejected.

SQLite exercises the detailed cases. Native MySQL checks use the existing unique-database harness and run against both supported database setups. Consuming-application repositories are not fixtures and are not modified.
