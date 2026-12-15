<?php

declare(strict_types=1);

namespace KalyDbExample\TypedBlog;

use DateTimeImmutable;
use Kaly\Db\Database;
use Kaly\Db\Row;
use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SqlAssembler;
use Kaly\Db\Table;
use RuntimeException;

require dirname(__DIR__) . '/tests/bootstrap.php';

enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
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
        $r = new Row($row);
        return new self(id: $r->int('id'), email: $r->string('email'), name: $r->string('name'));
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
        public DateTimeImmutable $lastEditedAt,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row);
        return new self(
            id: $r->int('id'),
            authorId: $r->int('author_id'),
            slug: $r->string('slug'),
            title: $r->string('title'),
            status: $r->enum('status', PostStatus::class),
            metadata: $r->jsonMap('metadata'),
            rating: $r->decimal('rating'),
            publishedAt: $r->dateTimeOrNull('published_at'),
            lastEditedAt: $r->dateTime('last_edited_at'),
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

$db = Database::connect('sqlite::memory:');
$schemaDir = dirname(__DIR__) . '/examples/blog-schema/sqlite';
$schema = SqlAssembler::assemble(CatalogLoader::load($schemaDir . '/catalog.json'));
SchemaBuilder::build($db->pdo(), $schema);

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
