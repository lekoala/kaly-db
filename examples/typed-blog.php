<?php

declare(strict_types=1);

namespace KalyDbExample\TypedBlog;

use DateTimeImmutable;
use Kaly\Db\Database;
use Kaly\Db\Table;
use RuntimeException;
use UnexpectedValueException;

require dirname(__DIR__) . '/tests/bootstrap.php';

enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}

/** @param array<string,mixed> $row */
function rowValue(array $row, string $key): mixed
{
    if (!array_key_exists($key, $row)) {
        throw new UnexpectedValueException('Missing row column: ' . $key);
    }
    return $row[$key];
}

/** @param array<string,mixed> $row */
function rowInt(array $row, string $key): int
{
    $value = rowValue($row, $key);
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && preg_match('/\A-?[0-9]+\z/', $value) === 1 && (string) (int) $value === $value) {
        return (int) $value;
    }
    throw new UnexpectedValueException('Expected an integer row value for ' . $key);
}

/** @param array<string,mixed> $row */
function rowString(array $row, string $key): string
{
    $value = rowValue($row, $key);
    if (!is_string($value)) {
        throw new UnexpectedValueException('Expected a string row value for ' . $key);
    }
    return $value;
}

function strictInstant(string $value, string $key): DateTimeImmutable
{
    $instant = DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', $value);
    if ($instant === false || $instant->format('Y-m-d H:i:sP') !== $value) {
        throw new UnexpectedValueException('Expected a Y-m-d H:i:sP instant for ' . $key);
    }
    return $instant;
}

/** @param array<string,mixed> $row */
function rowInstant(array $row, string $key): DateTimeImmutable
{
    return strictInstant(rowString($row, $key), $key);
}

/** @param array<string,mixed> $row */
function rowNullableInstant(array $row, string $key): ?DateTimeImmutable
{
    $value = rowValue($row, $key);
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        throw new UnexpectedValueException('Expected a nullable string instant for ' . $key);
    }
    return strictInstant($value, $key);
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function rowJsonObject(array $row, string $key): array
{
    $json = rowString($row, $key);
    if (!str_starts_with(ltrim($json), '{')) {
        throw new UnexpectedValueException('Expected a JSON object for ' . $key);
    }
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new UnexpectedValueException('Expected a JSON object for ' . $key);
    }
    foreach (array_keys($decoded) as $decodedKey) {
        if (!is_string($decodedKey)) {
            throw new UnexpectedValueException('Expected string keys in JSON object for ' . $key);
        }
    }
    /** @var array<string,mixed> $decoded */
    return $decoded;
}

final readonly class AuthorRow
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(rowInt($row, 'id'), rowString($row, 'email'), rowString($row, 'name'));
    }
}

final readonly class PostRow
{
    /**
     * @param array<string,mixed> $metadata
     */
    public function __construct(
        public int $id,
        public int $authorId,
        public string $slug,
        public string $title,
        public PostStatus $status,
        public array $metadata,
        public string $rating,
        public ?DateTimeImmutable $publishedAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $status = PostStatus::tryFrom(rowString($row, 'status'));
        if ($status === null) {
            throw new UnexpectedValueException('Unknown post status');
        }
        return new self(
            rowInt($row, 'id'),
            rowInt($row, 'author_id'),
            rowString($row, 'slug'),
            rowString($row, 'title'),
            $status,
            rowJsonObject($row, 'metadata'),
            rowString($row, 'rating'),
            rowNullableInstant($row, 'published_at'),
            rowInstant($row, 'updated_at'),
        );
    }
}

/**
 * Application-owned table catalog. This class is deliberately mechanical:
 * it is the shape a future schema generator can emit without runtime support.
 */
final readonly class Tables
{
    public function __construct(
        private Database $db,
    ) {}

    /**
     * Blog posts, including drafts and archived articles.
     * @return Table<PostRow>
     */
    public function posts(): Table
    {
        return $this->db->table('posts', map: PostRow::fromRow(...));
    }

    /**
     * Registered authors.
     * @return Table<AuthorRow>
     */
    public function authors(): Table
    {
        return $this->db->table('authors', map: AuthorRow::fromRow(...));
    }
}

final readonly class PostsRepository
{
    public function __construct(
        private Tables $tables,
    ) {}

    /** @return list<PostRow> */
    public function findPublished(): array
    {
        return $this->tables->posts()->fetchBy(['status' => PostStatus::Published], ['published_at' => 'DESC']);
    }

    public function findBySlug(string $slug): ?PostRow
    {
        return $this->tables->posts()->fetchOneBy(['slug' => $slug]);
    }
}

function readSql(string $path): string
{
    $sql = file_get_contents($path);
    if (!is_string($sql)) {
        throw new RuntimeException('Could not read SQL file: ' . $path);
    }
    return $sql;
}

$db = Database::connect('sqlite::memory:');
$schemaDir = dirname(__DIR__) . '/examples/blog-schema/sqlite';
foreach (['schema/001-authors.sql', 'schema/002-posts.sql', 'schema/003-views.sql'] as $source) {
    $db->executeScript(readSql($schemaDir . '/' . $source));
}
$db->executeScript(readSql($schemaDir . '/fixtures/reference.sql'));

$tables = new Tables($db);
$repository = new PostsRepository($tables);

// Static-analysis and IDE check: no local @var annotation is needed here.
$published = $repository->findPublished();
foreach ($published as $post) {
    echo $post->slug . ': ' . $post->status->value . ' by author ' . $post->authorId . PHP_EOL;
}

$missing = $repository->findBySlug('missing');
if ($missing !== null || $published === []) {
    throw new RuntimeException('Unexpected typed blog example result');
}
