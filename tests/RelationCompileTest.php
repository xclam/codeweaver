<?php

namespace WildFoundry\CodeWeaver\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Orchestra\Testbench\TestCase;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\CompilationException;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityEditor;
use WildFoundry\CodeWeaver\Providers\CodeWeaverServiceProvider;
use WildFoundry\CodeWeaver\Services\CompanyContext;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Lot 1B-c — fundamental relations through the compiler (CCT §6.3):
 * belongsTo (nullable FK + index + constraint), hasMany (model side only),
 * belongsToMany (deterministic alphabetical pivot), differential migration
 * on a compiled entity, editor persistence, idempotence, uncompiled target
 * refusal and conservative no-op on relation removal.
 */
class RelationCompileTest extends TestCase
{
    private $company;

    private const BOOK_UUID = 'rel-book-0000-0000-000000000000';

    private const AUTHOR_UUID = 'rel-author-0000-0000-00000000000';

    protected function getPackageProviders($app): array
    {
        return [
            \Livewire\LivewireServiceProvider::class,
            \BladeUI\Icons\BladeIconsServiceProvider::class,
            \BladeUI\Heroicons\BladeHeroiconsServiceProvider::class,
            CodeWeaverServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');

        $app['config']->set('database.connections.testing', [
            'driver'    => env('DB_TEST_DRIVER', 'sqlite'),
            'database'  => env('DB_TEST_DATABASE', ':memory:'),
            'host'      => env('DB_HOST', '127.0.0.1'),
            'port'      => env('DB_PORT', '3306'),
            'username'  => env('DB_USERNAME', 'root'),
            'password'  => env('DB_PASSWORD', ''),
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix'    => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanGeneratedArtifacts();
        $this->artisan('db:wipe', ['--database' => 'testing']);
        $this->loadLaravelMigrations(['--database' => 'testing']);
        Artisan::call('migrate', ['--database' => 'testing']);

        $company = \WildFoundry\CodeWeaver\Models\Company::create(['name' => 'Relation Co', 'code' => 'RC', 'is_default' => true]);
        $this->company = $company;

        $this->actingAs($this->createAdminUser());

        $this->compile($this->authorSchema());
    }

    protected function tearDown(): void
    {
        $this->cleanGeneratedArtifacts();

        parent::tearDown();
    }

    /** @test */
    public function test_belongs_to_compiles_a_nullable_foreign_key_with_constraint(): void
    {
        $this->compile($this->bookSchema(relations: [
            ['name' => 'author', 'type' => 'belongsTo', 'target' => 'Author'],
        ]));

        $this->assertTrue(Schema::hasColumn('books', 'author_id'));

        $migration = file_get_contents($this->migrationPath('create_books_table'));
        $this->assertStringContainsString("unsignedBigInteger('author_id')->nullable()", $migration);
        $this->assertStringContainsString("\$table->index('author_id')", $migration);
        $this->assertStringContainsString("->references('id')->on('authors')->nullOnDelete()", $migration);

        $this->loadGeneratedModels();

        $baseModel = file_get_contents(base_path('app/CodeWeaver/Generated/Models/BaseBook.php'));
        $this->assertStringContainsString('public function author()', $baseModel);
        $this->assertStringContainsString("belongsTo(\App\Models\Author::class, 'author_id')", $baseModel);
        $this->assertStringContainsString("'author_id'", $baseModel, 'The relation FK must be fillable so forms/screens can persist it.');

        $routes = (string) @file_get_contents(base_path('routes/codeweaver.php'));
        $this->assertStringContainsString('codeweaver.company', $routes, 'Generated CRUD routes must establish the company context.');

        $author = $this->createAuthor('Victor Hugo');
        $book = $this->createBook(['title' => 'Les Misérables', 'author_id' => $author->id]);

        $this->assertSame($author->id, $this->asCompany(fn () => $book->author->id));
    }

    /** @test */
    public function test_has_many_is_model_side_only_and_walks_the_relation(): void
    {
        $this->compile($this->bookSchema());

        $this->compile($this->authorSchema(relations: [
            ['name' => 'books', 'type' => 'hasMany', 'target' => 'Book'],
        ]));

        $this->assertFalse(Schema::hasColumn('authors', 'book_id'), 'hasMany must not add SQL to the declaring table.');

        $this->loadGeneratedModels();

        $baseModel = file_get_contents(base_path('app/CodeWeaver/Generated/Models/BaseAuthor.php'));
        $this->assertStringContainsString('public function books()', $baseModel);
        $this->assertStringContainsString("hasMany(\App\Models\Book::class, 'author_id')", $baseModel);
    }

    /** @test */
    public function test_belongs_to_many_creates_the_deterministic_pivot(): void
    {
        $this->compile($this->bookSchema());
        $this->compile($this->tagSchema(relations: [
            ['name' => 'books', 'type' => 'belongsToMany', 'target' => 'Book'],
        ]));

        $this->assertTrue(Schema::hasTable('books_tags'), 'Pivot table must be alphabetical: books_tags.');
        $this->assertTrue(Schema::hasColumn('books_tags', 'book_id'));
        $this->assertTrue(Schema::hasColumn('books_tags', 'tag_id'));

        $this->loadGeneratedModels();

        $baseModel = file_get_contents(base_path('app/CodeWeaver/Generated/Models/BaseTag.php'));
        $this->assertStringContainsString('public function books()', $baseModel);
        $this->assertStringContainsString("belongsToMany(\App\Models\Book::class, 'books_tags', 'tag_id', 'book_id')", $baseModel);

        $book = $this->createBook(['title' => 'Dune']);
        $tag = \App\Models\Tag::create(['label' => 'sci-fi']);

        $tag->books()->attach($book->id);

        $this->assertDatabaseHas('books_tags', ['book_id' => $book->id, 'tag_id' => $tag->id]);
    }

    /** @test */
    public function test_adding_a_relation_to_a_compiled_entity_runs_a_differential_migration(): void
    {
        $this->compile($this->bookSchema());
        $before = $this->relationMigrationFiles();

        $this->compile($this->bookSchema(relations: [
            ['name' => 'author', 'type' => 'belongsTo', 'target' => 'Author'],
        ]));

        $new = array_values(array_diff($this->relationMigrationFiles(), $before));
        $this->assertCount(1, $new, 'Adding a relation must produce exactly one migration.');
        $this->assertStringContainsString('alter_books_table', $new[0]);
        $migration = file_get_contents(database_path('migrations/' . $new[0]));
        $this->assertStringContainsString("unsignedBigInteger('author_id')->nullable()", $migration);
        $this->assertTrue(Schema::hasColumn('books', 'author_id'));
    }

    /** @test */
    public function test_entity_editor_persists_relations_and_compiles_them(): void
    {
        $this->compile($this->bookSchema());

        $component = Livewire::test(EntityEditor::class, ['uuid' => self::BOOK_UUID])
            ->set('relations', [[
                'name'        => 'author',
                'type'        => 'belongsTo',
                'target'      => 'Author',
                'foreign_key' => '',
            ]]);

        $component->call('validateEntity')->assertHasNoErrors();
        $this->assertNull($component->get('compilationError'));
        $this->assertTrue(Schema::hasColumn('books', 'author_id'));
        $this->assertContains('Author', $component->instance()->compiledEntities(), 'Compiled entities are offered as relation targets.');
        $this->assertNotContains('Book', $component->instance()->compiledEntities(), 'The edited entity is not its own relation target.');

        // Same-request route visibility is asserted in
        // test_generated_routes_are_registered_by_the_loader: the Livewire
        // test harness discards the sub-request's router, so it cannot be
        // observed through the component call.

        $reloaded = Livewire::test(EntityEditor::class, ['uuid' => self::BOOK_UUID])->instance();
        $this->assertCount(1, $reloaded->relations, 'Relations must survive save + reload.');
        $this->assertSame('author', $reloaded->relations[0]['name']);
        $this->assertSame('belongsTo', $reloaded->relations[0]['type']);
        $this->assertSame('Author', $reloaded->relations[0]['target']);
    }

    /** @test */
    public function test_recompiling_the_same_schema_is_idempotent(): void
    {
        $this->compile($this->bookSchema(relations: [
            ['name' => 'author', 'type' => 'belongsTo', 'target' => 'Author'],
        ]));
        $before = $this->relationMigrationFiles();

        $this->compile($this->bookSchema(relations: [
            ['name' => 'author', 'type' => 'belongsTo', 'target' => 'Author'],
        ]));

        $this->assertSame($before, $this->relationMigrationFiles(), 'An unchanged schema (relations included) must not produce a migration.');
    }

    /** @test */
    public function test_a_relation_to_an_uncompiled_entity_is_refused(): void
    {
        $this->expectException(CompilationException::class);
        $this->expectExceptionMessage('Publisher');

        $this->compile($this->bookSchema(relations: [
            ['name' => 'publisher', 'type' => 'belongsTo', 'target' => 'Publisher'],
        ]));
    }

    /** @test */
    public function test_removing_a_relation_is_a_conservative_no_op(): void
    {
        $this->compile($this->bookSchema(relations: [
            ['name' => 'author', 'type' => 'belongsTo', 'target' => 'Author'],
        ]));
        $before = $this->relationMigrationFiles();

        $this->compile($this->bookSchema());

        $this->assertSame($before, $this->relationMigrationFiles(), 'Removing a relation must not drop anything.');
        $this->assertTrue(Schema::hasColumn('books', 'author_id'), 'The FK column must be preserved.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function compile(array $schema): EntityDefinition
    {
        $processor = app(SchemaProcessor::class);
        $definition = $processor->save($schema);

        app(CompilerPipeline::class)->run($definition, runMigrate: true);

        return $definition;
    }

    private function authorSchema(array $relations = []): array
    {
        return [
            'id'     => self::AUTHOR_UUID,
            'entity' => ['name' => 'Author', 'table' => 'authors', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'searchable' => true, 'label' => 'Name'],
            ],
            'relations' => $relations,
        ];
    }

    private function bookSchema(?string $id = null, array $relations = []): array
    {
        return [
            'id'     => $id ?? self::BOOK_UUID,
            'entity' => ['name' => 'Book', 'table' => 'books', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'searchable' => true, 'label' => 'Title'],
            ],
            'relations' => $relations,
        ];
    }

    private function tagSchema(array $relations = []): array
    {
        return [
            'entity' => ['name' => 'Tag', 'table' => 'tags', 'module_type' => 'standard'],
            'fields' => [
                ['name' => 'label', 'type' => 'string', 'searchable' => true, 'label' => 'Label'],
            ],
            'relations' => $relations,
        ];
    }

    private function createAdminUser(): object
    {
        $model = config('auth.providers.users.model', \App\Models\User::class);

        (new $model())->forceFill([
            'name'     => 'Admin User',
            'email'    => 'relation-admin@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password'),
        ])->save();

        $user = $model::where('email', 'relation-admin@example.com')->first();
        app(\WildFoundry\CodeWeaver\Services\AccessManager::class)->assignRole($user, 'admin');

        return $user;
    }

    private function asCompany(callable $callback): mixed
    {
        return app(CompanyContext::class)->runFor($this->company->id, $callback);
    }

    private function createAuthor(string $name): \App\Models\Author
    {
        $this->loadGeneratedModels();

        return $this->asCompany(fn () => \App\Models\Author::create(['name' => $name]));
    }

    private function createBook(array $attributes): \App\Models\Book
    {
        $this->loadGeneratedModels();

        // Relation foreign keys are fillable (ModelGeneratorStep adds them),
        // so a screen/CRUD submit can persist them without forceFill.
        return $this->asCompany(fn () => \App\Models\Book::create($attributes));
    }

    private function loadGeneratedModels(): void
    {
        $pairs = [
            [base_path('app/CodeWeaver/Generated/Models/BaseAuthor.php'), \App\CodeWeaver\Generated\Models\BaseAuthor::class],
            [base_path('app/Models/Author.php'), \App\Models\Author::class],
            [base_path('app/CodeWeaver/Generated/Models/BaseBook.php'), \App\CodeWeaver\Generated\Models\BaseBook::class],
            [base_path('app/Models/Book.php'), \App\Models\Book::class],
            [base_path('app/CodeWeaver/Generated/Models/BaseTag.php'), \App\CodeWeaver\Generated\Models\BaseTag::class],
            [base_path('app/Models/Tag.php'), \App\Models\Tag::class],
        ];

        foreach ($pairs as [$path, $class]) {
            if (file_exists($path) && ! class_exists($class)) {
                require $path;
            }
        }
    }

    private function migrationPath(string $suffix): string
    {
        $files = glob(database_path('migrations/*' . $suffix . '.php')) ?: [];
        $this->assertNotEmpty($files, "Expected a migration matching {$suffix}.");

        return $files[0];
    }

    /** @return string[] Basenames of the authors/books/tags migration files. */
    private function relationMigrationFiles(): array
    {
        $files = glob(database_path('migrations/*_table.php')) ?: [];

        return collect($files)
            ->map(fn ($file) => basename($file))
            ->filter(fn ($name) => (bool) preg_match('/(authors|books|tags|books_tags)_table/', $name))
            ->sort()
            ->values()
            ->all();
    }

    private function cleanGeneratedArtifacts(): void
    {
        foreach (glob(database_path('migrations/*_table.php')) ?: [] as $file) {
            foreach (['authors', 'books', 'tags', 'books_tags'] as $table) {
                if (str_contains(basename($file), $table)) {
                    @unlink($file);
                }
            }
        }

        foreach ([
            base_path('routes/codeweaver.php'),
            base_path('app/CodeWeaver'),
            base_path('app/Models'),
            base_path('app/Livewire'),
            base_path('resources/views/builder-generated'),
        ] as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
    }
}
