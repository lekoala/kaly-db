# Values, parameters and row decoding

Input conversion is explicit, and output decoding happens in application-owned mappers. kaly-db does not silently coerce values in either direction.

## Input parameters

Integers, booleans, `null` and strings are bound with the matching PDO type. Backed enums bind their backing value unless a custom encoder handles them first. Finite floats are bound as text and remain approximate: use strings for exact decimals such as money. Arrays and unknown objects are rejected rather than guessed.

```php
use Kaly\Db\Parameter;

$db->execute('UPDATE settings SET data = ? WHERE id = ?', [Parameter::json($data), 1]);
$db->execute('INSERT INTO files (content) VALUES (?)', [Parameter::lob($stream)]);
```

`Parameter` also offers `text()`, `integer()`, `boolean()` and `null()` when you need to force a type. `Parameter::json(null)` binds the JSON text `null`; use `Parameter::null()` for SQL `NULL`.

## Dates

Date objects are rejected until you choose how they are stored:

```php
use Kaly\Db\DateTimeEncoder;

$db = Database::connect('sqlite:app.sqlite', encoders: [new DateTimeEncoder()]);
```

The default format is UTC with microseconds and offset (`2026-01-02 03:04:05.000000+00:00`). Pass another format or timezone to match your column type. For other value objects, implement `ParameterEncoder`. Encoders are tried in order; the first one that returns a `Parameter` wins. This includes backed enums: a matching encoder overrides the built-in backing-value fallback.

The library never calls `now()`: pass the time from your application clock.

```php
$posts->update(['published_at' => $clock->now()], ['id' => $id, 'published_at' => null]);
```

Persisted timestamps need an explicit meaning and scope. Prefer event or operation names such as `published_at`, `registered_at` or `synchronized_at` over generic timestamps added by convention, and do not use time itself as a content-change detector or optimistic-locking token. See [explicit temporal metadata and change tracking](persistence.md).

## Decoding row values

`Row` is the small output-side companion to `Parameter`: construct it inside an explicit mapper and decode columns by contract. It does no reflection or automatic hydration.

```php
use Kaly\Db\Row;

final readonly class PostRow
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public int $id,
        public PostStatus $status,
        public array $metadata,
        public string $rating,
        public ?DateTimeImmutable $publishedAt,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row);
        return new self(
            id: $r->int('id'),
            status: $r->enum('status', PostStatus::class),
            metadata: $r->jsonMap('metadata'),
            rating: $r->decimal('rating'),
            publishedAt: $r->dateTimeOrNull('published_at'),
        );
    }
}
```

The surface is `value()` plus `int()`, `string()`, `bool()`, `float()`, `decimal()`, `jsonMap()`, `jsonList()`, `dateTime()` and `enum()`, each typed accessor also having an `OrNull` variant. A missing column, a SQL `NULL` in a non-nullable accessor and an invalid representation are distinct `UnexpectedValueException` diagnostics naming the column. `OrNull` means the column is nullable; it never turns malformed JSON, a bad enum backing value or another conversion error into `null`.

Conversions accept only representations PDO drivers actually use for the requested contract: canonical integer text as well as integers, boolean values or their `0`/`1`/`t`/`f` driver representations, finite numeric floats, exact decimal text, JSON text and backed-enum backing values. Strings and exact decimals are not coerced from arbitrary scalars. Nonzero float text that underflows to zero is rejected rather than silently becoming `0.0`. `decimal()` preserves scale (`"9.50"` stays `"9.50"`) and rejects approximate floats; store exact decimals in native decimal types or text, not in a float column.

`dateTime()` accepts SQL date-time text such as `2026-01-02 03:04:05[.123456]+00:00`, including PostgreSQL's compact numeric offsets and `Z`, with numeric offsets bounded to ±15:59. It requires an explicit offset because a naive `TIMESTAMP`/`DATETIME` has no timezone to invent, and accepts at most six fractional digits because more precision would otherwise be truncated silently. Civil dates and naive times remain application contracts outside this class. `jsonMap()` rejects numeric object keys because PHP arrays cast them to integers and could no longer honor `array<string,mixed>`. JSON integers beyond PHP's integer range decode as strings so their digits are not silently lost. Valid JSON of the wrong object/list shape is distinguished from malformed JSON and the diagnostic points to the complementary accessor.
