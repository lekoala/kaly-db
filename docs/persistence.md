# Explicit temporal metadata and change tracking

kaly-db does not manage timestamps, revisions, aggregate state or audit history. It executes the SQL and transactions the application writes. The guidance below is therefore a design discipline for application persistence, not a guarantee added by the library.

What kaly-db does provide is narrower: explicit statement execution, parameter binding and a transaction callback that commits or rolls back as one database operation. It does not know whether a row is an aggregate root, whether a write was semantically unchanged, whether a revision predicate is correct, or whether a timestamp is meaningful. Those properties must be designed and tested by the application.

## Temporal metadata

Do not add `created_at`, `updated_at` or `deleted_at` columns by convention. A persisted timestamp should answer an identified business or operational question, and its name should say which one:

- `registered_at`: when an account registration became effective;
- `published_at`: when content was published;
- `cancelled_at`: when a cancellation became effective;
- `last_seen_at`: when an external system or actor was last observed;
- `synchronized_at`: when a synchronization input was applied.

Generic names remain acceptable when their meaning, ownership and scope are documented. `updated_at` is otherwise ambiguous: it can mean row write time, entity modification, aggregate modification, last user edit, synchronization time or a forced persistence marker.

Do not introduce automatic timestamp management or soft deletion without an explicit requirement. Application-managed instants come from an explicit application clock; kaly-db deliberately has no clock dependency. Database defaults and triggers are schema behavior, not a hidden substitute for application time. Use them only as a deliberate documented contract, and test the behavior against the real engine.

When a modification timestamp is required, define its scope before naming it:

- **row**: the row representation changed;
- **entity**: the entity's own meaningful state changed;
- **aggregate**: the root or one owned child changed;
- **business event**: a domain event occurred, whether or not other state changed.

Those scopes are not interchangeable. A row can be rewritten identically, an aggregate can change through a child while its root row does not, and a business event can matter even when it leaves no content difference.

## Time, content and revisions are distinct

| Mechanism | Responsibility |
| --- | --- |
| Timestamp | When an event or change occurred |
| Content comparison | Whether the state has effectively changed |
| Content hash | Identity of a canonical representation |
| Revision counter | Distinguishing successive revisions |
| Optimistic locking | Rejecting conflicting concurrent writes |
| Audit history | Recording what happened, when and potentially by whom |

Do not use a timestamp as a substitute for the other mechanisms:

- time can advance without any state change;
- several effective changes can share the same clock value, especially with a frozen or low-resolution clock;
- a clock does not identify which revision a writer observed;
- an identical write request is not necessarily a state change.

Prefer direct content comparison when it is sufficient. A content hash is optional and useful mainly when comparison or transfer of the full canonical representation is expensive. A hash requires canonicalization: stable field ordering, encoding, numeric representation, whitespace rules, null/absence rules and child ordering must be deterministic. Otherwise equal states can produce different hashes.

Content identity is not revision identity. Restoring previous content can reproduce an earlier hash, but it must produce a new revision: the state reached that content through a later change.

In conventional state-based persistence, audit history is additive evidence, not the source of current state. If it is required, record the event, actor identity or authorization context, application time and relevant before/after representation in the same transaction as the state change. Do not use the audit table as an implicit optimistic lock or reconstruct “current revision” from it unless that is an explicit, tested design. Event-sourced persistence is a different model: its event history is precisely the source of state.

## PostgreSQL optimistic locking recipe

Use an integer revision when concurrent writers must not silently overwrite one another. The revision is not a timestamp and is not exposed as proof of content identity. This example uses one aggregate root and owned children:

```sql
CREATE TABLE documents (
  id bigint PRIMARY KEY,
  title text NOT NULL,
  body text NOT NULL,
  revision bigint NOT NULL,
  content_changed_at timestamptz NULL,
  CHECK (revision >= 0)
);

CREATE TABLE document_blocks (
  document_id bigint NOT NULL REFERENCES documents(id) ON DELETE CASCADE,
  position integer NOT NULL,
  kind text NOT NULL,
  content text NOT NULL,
  PRIMARY KEY (document_id, position)
);
```

`content_changed_at` is optional. In this example it means “when the document aggregate's effective content last changed”, not “whenever the root row was written”. `NULL` means no post-creation content change; use a separate event timestamp if creation itself is meaningful. Omit the column when no consumer needs that fact. Initialize `revision` explicitly when inserting the root.

The write transaction must classify the outcome before writing. A single conditional `UPDATE` returning zero rows cannot distinguish a missing record, a stale revision and a semantically unchanged write.

There are two legitimate stale/no-op contracts:

| Situation | Strict version precondition | Idempotent content write |
| --- | --- | --- |
| Current revision, identical content | No-op | No-op |
| Current revision, different content | Effective change | Effective change |
| Stale revision, identical content | Reject | No-op |
| Stale revision, different content | Reject | Reject |

Use the strict contract when the revision is a precondition supplied by the caller, as with HTTP `If-Match`: a request based on an old revision is rejected even when rewriting it would be harmless. Use the idempotent content contract for synchronization or retries where reaching the requested state matters more than the revision originally observed. The recipe below implements the idempotent content contract. For the strict contract, compare the locked row's revision before comparing content.

kaly-db does not implicitly encode `DateTimeInterface` parameters. The example assumes `$db` was configured with `encoders: [new DateTimeEncoder()]`; alternatively pass an already formatted scalar instead of `$now`.

```php
$db->transactional(static function (Database $tx) use ($id, $expectedRevision, $input, $now): void {
    $document = $tx->fetchOne(
        'SELECT id, title, body, revision FROM documents WHERE id = ? FOR UPDATE',
        [$id],
    );

    if ($document === null) {
        throw DocumentNotFound::withId($id);
    }
    $blocks = $tx->fetchAll(
        'SELECT position, kind, content FROM document_blocks WHERE document_id = ? ORDER BY position FOR UPDATE',
        [$id],
    );

    if (DocumentContent::canonical($document, $blocks) === DocumentContent::canonicalInput($input)) {
        return; // no-op: revision and content_changed_at remain unchanged
    }
    if ((int) $document['revision'] !== $expectedRevision) {
        throw StaleDocumentRevision::forDocument($id);
    }

    $updated = $tx->execute(
        'UPDATE documents
         SET title = ?, body = ?, revision = revision + 1, content_changed_at = ?
         WHERE id = ? AND revision = ?',
        [$input->title, $input->body, $now, $id, $expectedRevision],
    );
    if ($updated !== 1) {
        throw new LogicException('Locked document revision changed unexpectedly');
    }

    $tx->execute('DELETE FROM document_blocks WHERE document_id = ?', [$id]);
    foreach ($input->blocks as $position => $block) {
        $tx->execute(
            'INSERT INTO document_blocks (document_id, position, kind, content) VALUES (?, ?, ?, ?)',
            [$id, $position, $block->kind, $block->content],
        );
    }
});
```

The important properties are:

1. Every aggregate writer locks the root row first with `SELECT ... FOR UPDATE` inside the transaction. Use the same ordering everywhere to avoid writer deadlock cycles.
2. Canonical root and child content are compared with the locked current state before any write. Identical input is a no-op even when the clock advanced; because this recipe implements the idempotent content contract, that includes a retry whose revision is no longer current.
3. The expected revision is compared with the **locked current row** before an effective write. An earlier client-side read is input, not proof of currency.
4. `revision = revision + 1` is atomic in the database. Do not increment by reading, adding in PHP and writing the result without the revision predicate.
5. The conditional `UPDATE` keeps `revision = ?` as a defensive predicate. Because the row is already locked and checked, zero rows after that point indicate a broken writer contract or unexpected failure, not a normal stale outcome.
6. Children are written in the same transaction as the root revision increment. A rejected write therefore leaves no partially updated aggregate.
7. If only children changed, still increment the root revision once in that transaction; do not require a root-column change to make the aggregate revision advance.

For a child-only change, the root update can be reduced to:

```sql
UPDATE documents
SET revision = revision + 1, content_changed_at = ?
WHERE id = ? AND revision = ?
RETURNING revision;
```

PostgreSQL's default `READ COMMITTED` level is sufficient for this narrow contract when every writer obeys the root-first lock protocol. Use stronger isolation only for invariants that row locks do not cover. Writers that do not lock the root cannot reliably use one conditional update to classify all outcomes: after waiting for a concurrent writer, the predicate may be re-evaluated against a newer revision and simply match no row. The transaction then knows that the write did not happen, but not whether the row was missing, stale or already identical without inspecting the locked current state.

A retry policy belongs to the application. Retry only operations whose input can be reconciled with the newer revision; a stale blind overwrite should be rejected rather than replayed.

## Testing invariants

When an application adopts revisioned persistence, cover these behaviors with real database integration tests:

- saving identical content preserves the revision and modification timestamp;
- an effective change advances the revision even with a frozen clock;
- advancing the clock without changing state does not advance the revision;
- child changes participate in the aggregate's concurrency contract;
- two independent persistence contexts cannot silently overwrite one another;
- a rejected concurrent write does not partially modify aggregate state;
- restoring previous content does not restore an old revision.

Use the engine that provides the production guarantee. SQLite transaction behavior is not evidence for PostgreSQL concurrency semantics. Freeze or control the application clock in tests; never depend on wall-clock progression to prove that revision ordering works.

## Future schema policy validation

A future direction, deliberately not implemented here, is opt-in validation of architectural persistence policies against the deployed schema. The existing experimental `SchemaInventory` already reads part of the PostgreSQL and SQLite catalogs, and PostgreSQL `pg_catalog` exposes the facts needed to evaluate policies such as:

- disallowed generic column names with explicit exceptions;
- timestamp type and timezone policies;
- primary-key requirements;
- foreign-key indexing policies;
- explicit authorization of automatic timestamp defaults or triggers.

That work would need deterministic schema evidence, consumer-owned exceptions and clear coverage limits. Trigger, function, policy, sequence and extension coverage is currently incomplete. Treat this as a possible complement to PHP static analysis, not as a runtime schema API, migration framework or mandatory schema linter.
