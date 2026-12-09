<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;



use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\DomainEventCollector;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ScopeViolationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;
use Plugins\SchoolDocuments\Application\Services\DocumentService;
use Plugins\SchoolDocuments\Application\Services\SchoolDocumentsService;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Infrastructure\Defaults\UnverifiedOwners;
use Plugins\SchoolDocuments\Infrastructure\Defaults\UnverifiedStaff;
use Plugins\SchoolDocuments\Infrastructure\Persistence\RequestConnection;
use Plugins\SchoolDocuments\Provider;
use Plugins\SchoolDocuments\Tests\Support\DetachedPort;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;
use Plugins\SchoolDocuments\Tests\Support\TestContainer;

/**
 * THE SEAMS: `module.json` against the Provider, the Provider against a real
 * kernel container, and the published contract against what implements it.
 *
 * `module.json` is what the kernel reads. The Provider's `solves()` and
 * `requires()` are documentation that has to mirror it, and a mismatch is
 * silent, so only a test catches it.
 */
final class ContractWiringTest extends TestCase
{
    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return (array) json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/module.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function resolveWith(CoreContainer $core, string $scope = 'school.documents'): ModuleContainer
    {
        $container = new ModuleContainer($core);
        $container->setScope($scope);

        (new Provider())->register($container);

        return $container;
    }

    // ── The manifest ───────────────────────────────────────────────────────

    #[Test]
    public function the_provider_mirrors_the_manifest(): void
    {
        $manifest = $this->manifest();
        $provider = new Provider();

        $this->assertSame($manifest['solves'], $provider->solves());
        $this->assertSame($manifest['requires'], $provider->requires());
        $this->assertSame($manifest['exposes'], $provider->exposes());
    }

    #[Test]
    public function the_manifest_declares_what_the_kernel_needs(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('school-documents', $manifest['name']);
        $this->assertSame('module', $manifest['type']);
        $this->assertSame('school.documents', $manifest['solves']);
        // The prefix lives on its group now: the Pageflow page group sits beside
        // it at /documents, and a module-wide prefix would root that under /api.
        $this->assertArrayNotHasKey('routePrefix', $manifest);
        $this->assertSame('/api/documents', $manifest['groups'][0]['prefix']);
        $this->assertSame(['auth'], $manifest['groups'][0]['filters']);
        $this->assertSame([], $manifest['config'], 'no env var is read');
        $this->assertSame([], $manifest['emits'], 'nothing is published: docs/PORT.md §6');
    }

    #[Test]
    public function audit_trail_is_not_required_because_the_access_log_is_this_modules_own(): void
    {
        // The scaffold named it. Nothing here asks an audit sink anything: the log is a table of this module.
        $this->assertNotContains('audit.trail', $this->manifest()['requires']);
    }

    #[Test]
    public function the_published_contract_is_implemented_by_the_delegating_service(): void
    {
        $this->assertTrue(is_subclass_of(SchoolDocumentsService::class, SchoolDocumentsContract::class));
    }

    // ── The routes ─────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function routes(): array
    {
        $routes = [];

        foreach ($this->manifest()['groups'] as $group) {
            foreach ($group['routes'] as $route) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    #[Test]
    public function every_route_names_one_public_method_that_returns_the_kernel_response(): void
    {
        foreach ($this->routes() as $route) {
            $this->assertSame(1, substr_count($route['handler'], '@'), $route['handler']);

            [$class, $method] = explode('@', $route['handler']);

            $this->assertTrue(class_exists($class), "{$class} does not load");

            $ref = new \ReflectionMethod($class, $method);

            $this->assertTrue($ref->isPublic(), "{$route['handler']} is not public");
            $this->assertSame(Response::class, $ref->getReturnType()?->getName(), $route['handler']);
        }
    }

    #[Test]
    public function every_route_takes_a_request_then_exactly_one_string_per_placeholder(): void
    {
        foreach ($this->routes() as $route) {
            [$class, $method] = explode('@', $route['handler']);
            $params = (new \ReflectionMethod($class, $method))->getParameters();

            $this->assertSame(Request::class, (string) $params[0]->getType(), $route['handler']);

            $placeholders = preg_match_all('/\{[^}]+\}/', (string) $route['path']);
            $this->assertCount($placeholders + 1, $params, "{$route['handler']} takes the wrong number of arguments");

            foreach (array_slice($params, 1) as $p) {
                $this->assertSame('string', (string) $p->getType(), "{$route['handler']} parameter {$p->getName()}");
            }
        }
    }

    #[Test]
    public function route_names_are_unique_and_paths_start_with_a_slash(): void
    {
        $names = array_column($this->routes(), 'name');

        $this->assertSame(count($names), count(array_unique($names)));

        foreach ($this->routes() as $route) {
            $this->assertTrue(
                $route['path'] === '' || str_starts_with((string) $route['path'], '/'),
                (string) $route['path'],
            );
        }
    }

    #[Test]
    public function no_route_takes_a_free_path_parameter(): void
    {
        // {param:any} has no traversal guard. Nothing here reaches a filesystem through a route,
        // so no parameter is typed any or path.
        foreach ($this->routes() as $route) {
            $this->assertDoesNotMatchRegularExpression('/:(any|path)\}/', (string) $route['path']);
        }
    }

    #[Test]
    public function the_person_kind_is_an_enum_not_a_free_segment(): void
    {
        // A third kind of person cannot be reached by URL.
        $persons = array_values(array_filter(
            $this->routes(),
            static fn (array $r): bool => str_contains((string) $r['path'], '/persons/'),
        ));

        $this->assertNotEmpty($persons);

        foreach ($persons as $route) {
            $this->assertStringContainsString('enum(student|teacher|staff)', (string) $route['path']);
        }
    }

    #[Test]
    public function every_route_has_a_handler_entry_in_the_manifest(): void
    {
        // The kernel passes positionally, so a rename would not break the call. It would break the reader.
        $file = (string) file_get_contents(dirname(__DIR__, 2) . '/module.json');

        $this->assertSame(count($this->routes()), substr_count($file, '"handler"'));
    }

    // ── The container ──────────────────────────────────────────────────────

    #[Test]
    public function the_published_contract_resolves_for_the_module_scope(): void
    {
        $h = new DocumentHarness();

        $contract = $this->resolveWith($h->core(DocumentHarness::admin()))->make(SchoolDocumentsContract::class);

        $this->assertInstanceOf(SchoolDocumentsService::class, $contract);
        $h->discard();
    }

    #[Test]
    public function internal_services_are_refused_from_another_module_and_the_contract_is_not(): void
    {
        $h     = new DocumentHarness();
        $other = new ModuleContainer($h->core(DocumentHarness::admin()));
        $other->setScope('school.elsewhere');
        (new Provider())->register($other);

        try {
            $other->make(DocumentService::class);
            $this->fail('another module reached an internal service');
        } catch (ScopeViolationException) {
            // The boundary holds.
        }

        $this->assertInstanceOf(SchoolDocumentsContract::class, $other->make(SchoolDocumentsContract::class));
        $h->discard();
    }

    #[Test]
    public function one_connection_is_shared_by_every_repository_and_the_transaction_manager(): void
    {
        $h        = new DocumentHarness();
        $detached = new DetachedPort();
        $core     = $h->core(DocumentHarness::admin());
        $core->instance(TransactionManager::class, new TransactionManager($detached));

        $container = $this->resolveWith($core);

        $this->assertSame($h->db, $container->make(RequestConnection::class)->db);

        $container->make(SchoolDocumentsContract::class)->register(RegisterDocumentCommand::fromArray([
            'subject' => 'Lettre',
        ]));

        $this->assertSame(0, $detached->begins, 'the transaction ran on the core\'s handle — the rebind was lost');
        $this->assertSame(1, $h->count('school_documents'));
        $h->discard();
    }

    #[Test]
    public function a_port_the_project_already_bound_is_not_replaced_by_the_default(): void
    {
        $h    = new DocumentHarness();
        $core = $h->core(DocumentHarness::admin());

        $container = $this->resolveWith($core);

        $this->assertSame($h->staff, $container->make(StaffRecognition::class));
        $this->assertSame($h->owners, $container->make(OwnerRecognition::class));
        $h->discard();
    }

    #[Test]
    public function an_unbound_staff_and_owner_port_fall_back_to_the_unverified_defaults(): void
    {
        $core = new CoreContainer();
        $core->instance(DatabasePort::class, (new DocumentHarness())->db);
        $core->instance(StoragePort::class, new \Plugins\SchoolDocuments\Tests\Support\MemoryStorage());
        $core->instance(LoggerPort::class, new \Plugins\SchoolDocuments\Tests\Support\RecordingLogger());
        $core->instance(Identity::class, DocumentHarness::admin());
        $core->instance(DomainEventCollector::class, new DomainEventCollector());
        $core->instance(TransactionManager::class, new TransactionManager(new DetachedPort()));

        $container = $this->resolveWith($core);

        $this->assertInstanceOf(UnverifiedStaff::class, $container->make(StaffRecognition::class));
        $this->assertInstanceOf(UnverifiedOwners::class, $container->make(OwnerRecognition::class));
    }

    #[Test]
    public function a_bound_clock_governs_every_date_the_module_writes(): void
    {
        $h        = new DocumentHarness('2026-11-12 09:00:00');
        $contract = $this->resolveWith($h->core(DocumentHarness::admin()))->make(SchoolDocumentsContract::class);

        $view = $contract->register(RegisterDocumentCommand::fromArray(['subject' => 'Lettre']));

        $this->assertSame('2026-11-12 09:00:00', $view->row['created_at']);
        $this->assertSame('2026-11-12', $view->row['received_on'], 'the day of receipt is the clock\'s, not the server\'s');
        $h->discard();
    }

    #[Test]
    public function without_a_bound_clock_the_system_clock_is_used(): void
    {
        $h    = new DocumentHarness();
        $core = new CoreContainer();
        $core->instance(DatabasePort::class, $h->db);
        $core->instance(StoragePort::class, $h->storage);
        $core->instance(LoggerPort::class, $h->logger);
        $core->instance(Identity::class, DocumentHarness::admin());
        $core->instance(DomainEventCollector::class, new DomainEventCollector());
        $core->instance(TransactionManager::class, new TransactionManager(new DetachedPort()));

        $service = $this->resolveWith($core)->makeInScope(DocumentService::class, 'school.documents');
        $clock   = (new \ReflectionProperty(DocumentService::class, 'clock'))->getValue($service);

        $this->assertInstanceOf(\AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock::class, $clock);
        $h->discard();
    }

    #[Test]
    public function a_guest_is_refused_by_the_wiring_before_any_service_runs(): void
    {
        $h = new DocumentHarness();

        $this->expectException(DocumentRefused::class);

        $this->resolveWith($h->core(Identity::guest()))->make(SchoolDocumentsContract::class);
    }

    #[Test]
    public function the_author_is_the_person_and_their_kind_comes_from_the_role(): void
    {
        $h = new DocumentHarness();

        $container = $this->resolveWith($h->core(DocumentHarness::clerk('S-7', 'Mukamana')));
        $author    = $container->makeInScope(Author::class, 'school.documents');

        $this->assertSame('staff', $author->kind);
        $this->assertSame('S-7', $author->id);
        $this->assertSame('Mukamana', $author->name);
        $h->discard();
    }

    /**
     * Production binds DatabasePort TRANSIENTLY (the Database plugin): each make()
     * is a new PDO. A RequestConnection or TransactionManager bound with plain bind()
     * is rebuilt per resolution, so each repository gets its own handle. A harness
     * that binds the port with instance() cannot see this, so this one binds it
     * transiently.
     */
    #[Test]
    public function the_connection_is_SHARED_even_when_the_port_binding_is_transient(): void
    {
        $core = new CoreContainer();
        $core->bind(DatabasePort::class, static fn (): DatabasePort => new DetachedPort());

        $container = new ModuleContainer($core);
        $container->setScope('school.documents');
        (new Provider())->register($container);

        $this->assertNotSame(
            $core->make(DatabasePort::class),
            $core->make(DatabasePort::class),
            'the port binding under test is not transient, so this test proves nothing',
        );

        $first = $container->make(RequestConnection::class);

        $this->assertSame($first, $container->make(RequestConnection::class), 'RequestConnection is not shared');
        $this->assertSame($first->db, $container->make(RequestConnection::class)->db, 'two repositories would hold different handles');

        $manager = $container->make(TransactionManager::class);

        $this->assertSame($manager, $container->make(TransactionManager::class), 'a second manager carries its own depth counter');
        $this->assertSame($first->db, $this->portBehind($manager), 'the manager brackets a handle the writes never touch');
    }

    /** The handle a TransactionManager was constructed over. */
    private function portBehind(TransactionManager $manager): DatabasePort
    {
        $db = (new \ReflectionProperty(TransactionManager::class, 'db'))->getValue($manager);

        $this->assertInstanceOf(DatabasePort::class, $db);

        return $db;
    }
}
