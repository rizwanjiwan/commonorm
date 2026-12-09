# References to entities with association identifiers

## 1. Use the shared reference boundary

Use `rizwanjiwan\commonorm\Runtime\Scope::reference()` when creating a relationship from an already authorized identifier. It accepts a concrete entity class, a Doctrine identifier, and an optional explicit manager. Without the third argument it uses the manager bound by `Scope::useManager()` or the project's normal bootstrap. Explicit injection does not replace that binding.

For an independent example, `Profile` has an owning `Owner` association as its primary key, and `Entry` references `Profile`:

```php
use App\Database\entities\Entry;
use App\Database\entities\Profile;
use rizwanjiwan\commonorm\Runtime\Scope;

$profile = Scope::reference(Profile::class, $ownerId, $manager);
$entry = (new Entry())->setProfile($profile);

// Generated scalar setters use the same boundary and the bound request manager.
$entry->setProfileId($ownerId);
```

The mapping remains standard Doctrine XML. `Profile::$owner` remains `?Owner`; `Entry::$profile` remains `?Profile`. No parent entities are manufactured or persisted by reference resolution. The helper does not authorize identifiers, create a manager, alter a schema, or repair an invalid caller type.

## 2. Why raw getReference() fails on Doctrine 3.8.0

On a cold manager, `EntityManager::getReference(Profile::class, $ownerId)` passes the scalar identifier to `ProxyFactory::getProxy()`. Its native lazy-object path assigns that value directly to the identifier property. An association identifier holds an entity, so assigning an integer or string to `?Owner` raises `TypeError`. When the requested entity is already managed, the identity-map lookup returns it before proxy creation, masking the defect.

Passing `['owner' => $ownerId]` changes the identifier's shape but still supplies a scalar for a typed association. Passing an entity as the identifier also does not provide a reliable workaround: Doctrine uses flat scalar identifiers as identity-map keys. Do not normalize identifiers or construct/register proxies in application code.

Doctrine's [derived-identity documentation](https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/tutorials/composite-primary-keys.html) describes entity-valued identifier properties. [Issue #12417](https://github.com/doctrine/orm/issues/12417) and the open [upstream fix #12758](https://github.com/doctrine/orm/pull/12758) cover related identifier flattening problems; the pull request explicitly addresses this cold `getReference()` failure. The installed and tested ORM version is **3.8.0**. This package does not apply an unmerged vendor patch or require an upstream development branch.

`Scope::reference()` checks Doctrine's `containsForeignIdentifier` metadata. Ordinary identifiers go to Doctrine's existing `getReference()` API. Association-based identifiers go to its existing `find()` API, which hydrates the typed associations and owns identity-map registration. This is a narrow package workaround, not a replacement entity manager or proxy implementation.

## 3. Queries, identity, nulls, and missing rows

| Case | Behavior |
| --- | --- |
| Null identifier | Returns null without needing a manager or querying. Generated setters clear the association. |
| Ordinary scalar identifier, cold manager | Returns Doctrine's normal lazy reference. Reference creation and reading its identifier need no SELECT. |
| Association-based identifier, cold manager | Calls `find()`. The tested owning one-to-one fixtures require one SELECT to load the target and establish typed identifier associations. Other mappings/fetch strategies can require additional queries. |
| Already managed entity or hydrated proxy | Reuses the same object in that manager. An identity-map hit needs no SELECT and does not force proxy initialization. Reading unloaded non-identifier data may query later. |
| Different manager | Returns an object owned by that manager, not a detached object from the previous manager. |
| Cold association-based lookup returns no row | Throws `Doctrine\ORM\EntityNotFoundException` immediately. This includes an existing owner whose profile row is absent. A failed setter leaves its previous association intact. |
| Ordinary lazy reference points to a missing row | Creation still succeeds. Initializing it throws Doctrine's `EntityNotFoundException`; attempting an insert with an invalid foreign key fails at the database. |
| Row deleted after an entity/proxy entered the identity map | As with Doctrine `find()`, reference resolution does not revalidate cached rows. A retained uninitialized proxy can be returned without querying; initializing the missing row fails later. |

Handle `EntityNotFoundException` at the application's existing not-found/input boundary. Keep database foreign keys enabled. This helper is not a substitute for a fresh existence check, authorization, or transaction policy. It does not retry failed writes.

Tests cover `integer`, `smallint`, `string`, `guid`, and `bigint` identifiers, with BIGINT provided both as an integer and a numeric string. Scalar setters retain their generated types; values read back follow DBAL's conversion (for example, an in-range BIGINT numeric string can hydrate as an integer). The helper also delegates Doctrine's named identifier maps to the selected API. It does not broaden the generator's existing single-column relationship support or add composite foreign keys, arbitrary identifier value objects, or non-primitive primary-key support.

## 4. Deeper derived identifiers have upstream limits

For `Entry → Detail → Profile → Owner`, where both `Detail` and `Profile` have association-based identifiers, the tested supported path is:

1. Resolve an **existing** `Detail` with `Scope::reference()` or the generated `Entry::setDetailId()`.
2. Persist and flush `Entry`; its foreign key is retained.
3. Clear the manager and reload the child with a fetch join:

```php
use App\Database\query\EntryQuery;

$entry = EntryQuery::create($manager)
    ->joinDetail(true)
    ->filterById($entryId)
    ->requireOne();
```

The same integer/string/GUID/BIGINT matrix exercises that path on SQLite and MySQL. The fixture persists the owner/profile rows first, then persists the detail row through its typed association, flushes, and clears the manager before resolving the child reference. This establishes that staged parent creation works for this two-level shape; it does not claim every arbitrary-depth persistence sequence works.

A separate Doctrine 3.8.0 probe successfully resolved the existing deepest parent and persisted its child, but a cold `EntityManager::find(Entry::class, $entryId)` then failed in `UnitOfWork` while constructing the deeper lazy identifier reference: `Object of class ...Owner could not be converted to string`. Fetch-joined reload passed. The upstream report also describes identifier-flattening failures in other multi-level persistence paths. Do not assume that fixing scalar setters fixes arbitrary-depth Doctrine hydration/persistence. Reassess these limits after a released upstream fix is adopted.

## 5. Consumer upgrade and regeneration

Both the **installed package** and **generated bases** must be updated. A consumer pinned to `f92641bbea4fe41f8b79ce035ada04c870e9b3b0` will not receive this runtime helper through regeneration alone. Changing package source in another checkout does not update a separately installed Composer dependency.

1. After review, publish a commonorm revision containing this change through your normal process. This work is left uncommitted, so there is no replacement commit SHA yet. For a published feature branch, update the consumer constraint using its actual published SHA:

   ```sh
   composer require 'rizwanjiwan/commonorm:dev-codex/association-id-references#FIX_COMMIT_SHA' --no-update
   composer update rizwanjiwan/commonorm --with-dependencies
   composer show rizwanjiwan/commonorm
   ```

   Replace `FIX_COMMIT_SHA` with the real commit. If the reviewed fix is published on another branch or as a release, use that branch/release constraint instead. Confirm `composer.lock` records the intended source reference; `composer install` alone preserves the old pin.

2. In the consumer project, regenerate and check the bases using the newly installed package:

   ```sh
   vendor/bin/commonorm build
   vendor/bin/commonorm build --check
   ```

   Review the generated diff. Scalar relationship setters should call `Scope::reference(...)`. Concrete entity/query/repository files remain application-owned and are preserved. Review any concrete overrides of scalar setters separately.

3. Replace controller/service calls that directly use `EntityManager::getReference()` for association-identified targets. Regeneration cannot update handwritten callers. The following names are **consumer documentation examples only**; library code has no hardcoded references to these classes, and the new regression fixtures use generic models:

   ```php
   use rizwanjiwan\commonorm\Runtime\Scope;

   // Use the application's existing imports/namespaces for these three models.
   $info = Scope::reference(Stage1Info::class, $fileId, $manager);
   $employment = Scope::reference(Stage1EmploymentHistory::class, $fileId, $manager);
   $waiver = Scope::reference(Stage1WaiverApplication::class, $fileId, $manager);
   ```

   These correspond to `Stage1OtherName → Stage1Info → File`, `Stage1Job → Stage1EmploymentHistory → File`, and `WaiverPeople → Stage1WaiverApplication → File`. Use existing typed association setters to assign the returned objects, or regenerated scalar setters with the correct request manager bound. If an application needs a nullable lookup rather than an exception for a missing derived row, call the supported `$manager->find(Target::class, $id)` and handle its null result explicitly.

4. Run consumer tests against a fresh manager, including missing related rows, all three relationship chains, and persistence/reload. Review the newly immediate missing-row exception at existing error-handling boundaries. No database migration is needed for this reference-handling change. Keep the existing schema and native lazy objects enabled.

5. Fix the unrelated birthday caller in the application: a `VARCHAR(16)` mapping correctly generates `?string`. Convert the date to the application's intended string format before calling `setBirthday()`. This library change does not alter that mapping or accept `DateTimeImmutable` for a string column.

No consuming repository, browser integration, publication, or deployment is validated by the package suite.
