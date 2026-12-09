<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\DomainEventCollector;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory;
use Plugins\SchoolDocuments\Application\Services\DataQualityService;
use Plugins\SchoolDocuments\Application\Services\DocumentService;
use Plugins\SchoolDocuments\Application\Services\PersonDocumentService;
use Plugins\SchoolDocuments\Application\Services\SchoolDocumentsService;
use Plugins\SchoolDocuments\Application\Support\DocumentPresenter;
use Plugins\SchoolDocuments\Application\Support\Identifiers;
use Plugins\SchoolDocuments\Application\Support\UploadGate;
use Plugins\SchoolDocuments\Domain\Shared\Author;
use Plugins\SchoolDocuments\Infrastructure\Defaults\UnverifiedOwners;
use Plugins\SchoolDocuments\Infrastructure\Defaults\UnverifiedStaff;
use Plugins\SchoolDocuments\Infrastructure\Persistence\CounterRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DataQualityRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DocumentRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\FileRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\LogRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\PersonDocumentRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\RequestConnection;
use Plugins\SchoolDocuments\Infrastructure\Persistence\RowLocking;

/**
 * SchoolDocuments — wires the `school.documents` domain.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * THE TRANSACTION MANAGER IS REBOUND, NOT ASSUMED
 * ════════════════════════════════════════════════════════════════════════════
 *
 * `OnDemandLoader` builds the manager from the CORE container, which under the
 * Database plugin's transient `DatabasePort` is a second PDO handle. Every write
 * in this module goes through {@see RequestConnection}, so the manager must go
 * through the same one, or `begin()` brackets a connection nothing writes to.
 * `DetachedPort` in the tests exists to make that failure visible.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * AUTHOR: THE SIGNED-IN PERSON, OR A REFUSAL
 * ════════════════════════════════════════════════════════════════════════════
 *
 * Every write names an author. `authorFrom()` throws on a guest, and on any
 * role it does not know. It does NOT default an unknown role to the
 * administrator, which the grading port's `Provider` does, and which this
 * module must not copy: a role that grants the head's view of confidential
 * letters by accident is exactly the failure the confidentiality flag exists
 * to prevent.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * PORTS THIS MODULE DOES NOT OWN, AND WHAT IT DOES WHEN ONE IS MISSING
 * ════════════════════════════════════════════════════════════════════════════
 *
 *   StaffRecognition, OwnerRecognition — `school.directory` and `school.people`
 *     are not imported. Unbound, both answer "nobody can say" and are counted
 *     by the data-quality report. Bound by the project, they answer for real.
 *   StoredObjectInventory — optional. Unbound, the report says so.
 *   ClockPort — optional. Unbound, the system clock; every behaviour here that
 *     turns on the day takes it from this port, so a bound clock governs them all.
 *   StoragePort, LoggerPort — the kernel's own ports, required.
 */
final class Provider implements ModuleContract
{
    public function solves(): string
    {
        return 'school.documents';
    }

    /** @return list<string> module DOMAINS — mirrors module.json "requires" */
    public function requires(): array
    {
        return ['database.management', 'storage.local', 'school.directory'];
    }

    /** @return list<class-string> */
    public function exposes(): array
    {
        return [SchoolDocumentsContract::class];
    }

    public function register(ModuleContainer $container): void
    {
        // ONE connection for every repository AND the transaction manager.
        $container->singleton(
            RequestConnection::class,
            static fn ($c): RequestConnection => new RequestConnection($c->make(DatabasePort::class)),
        );

        // See the class docblock.
        $container->singleton(
            TransactionManager::class,
            static fn ($c): TransactionManager
                => new TransactionManager($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            RowLocking::class,
            static fn ($c): RowLocking => RowLocking::for($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            DocumentRepository::class,
            static fn ($c): DocumentRepository => new DocumentRepository(
                $c->make(RequestConnection::class)->db,
                $c->make(RowLocking::class),
            ),
        );

        $container->bindInternal(
            FileRepository::class,
            static fn ($c): FileRepository => new FileRepository($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            LogRepository::class,
            static fn ($c): LogRepository => new LogRepository($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            CounterRepository::class,
            static fn ($c): CounterRepository => new CounterRepository($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            PersonDocumentRepository::class,
            static fn ($c): PersonDocumentRepository => new PersonDocumentRepository($c->make(RequestConnection::class)->db),
        );

        $container->bindInternal(
            DataQualityRepository::class,
            static fn ($c): DataQualityRepository => new DataQualityRepository($c->make(RequestConnection::class)->db),
        );

        // Ports this module does not own. Guarded with has(): a project's
        // adapter survives, and an unconditional bind() would replace a working
        // directory with "nobody can say" and no sign of why.
        if (!$container->has(StaffRecognition::class)) {
            $container->bind(StaffRecognition::class, static fn (): StaffRecognition => new UnverifiedStaff());
        }

        if (!$container->has(OwnerRecognition::class)) {
            $container->bind(OwnerRecognition::class, static fn (): OwnerRecognition => new UnverifiedOwners());
        }

        $container->bindInternal(Author::class, fn ($c): Author => $this->authorFrom($c->make(Identity::class)));

        $container->bindInternal(Identifiers::class, static fn (): Identifiers => new Identifiers());
        $container->bindInternal(UploadGate::class, static fn (): UploadGate => new UploadGate());
        $container->bindInternal(DocumentPresenter::class, static fn (): DocumentPresenter => new DocumentPresenter());

        $container->bindInternal(
            DocumentService::class,
            fn ($c): DocumentService => new DocumentService(
                documents:   $c->make(DocumentRepository::class),
                files:       $c->make(FileRepository::class),
                log:         $c->make(LogRepository::class),
                counters:    $c->make(CounterRepository::class),
                staff:       $c->make(StaffRecognition::class),
                storage:     $c->make(StoragePort::class),
                transaction: $c->make(TransactionManager::class),
                collector:   $c->make(DomainEventCollector::class),
                clock:       $this->clock($c),
                ids:         $c->make(Identifiers::class),
                presenter:   $c->make(DocumentPresenter::class),
                logger:      $c->make(LoggerPort::class),
                author:      $c->make(Author::class),
                uploads:     $c->make(UploadGate::class),
            ),
        );

        $container->bindInternal(
            PersonDocumentService::class,
            fn ($c): PersonDocumentService => new PersonDocumentService(
                people:      $c->make(PersonDocumentRepository::class),
                log:         $c->make(LogRepository::class),
                owners:      $c->make(OwnerRecognition::class),
                storage:     $c->make(StoragePort::class),
                transaction: $c->make(TransactionManager::class),
                collector:   $c->make(DomainEventCollector::class),
                clock:       $this->clock($c),
                ids:         $c->make(Identifiers::class),
                presenter:   $c->make(DocumentPresenter::class),
                uploads:     $c->make(UploadGate::class),
                documents:   $c->make(DocumentService::class),
                logger:      $c->make(LoggerPort::class),
                author:      $c->make(Author::class),
            ),
        );

        $container->bindInternal(
            DataQualityService::class,
            fn ($c): DataQualityService => new DataQualityService(
                quality:   $c->make(DataQualityRepository::class),
                counters:  $c->make(CounterRepository::class),
                staff:     $c->make(StaffRecognition::class),
                owners:    $c->make(OwnerRecognition::class),
                storage:   $c->make(StoragePort::class),
                inventory: $c->has(StoredObjectInventory::class)
                    ? $c->make(StoredObjectInventory::class)
                    : null,
            ),
        );

        $container->bind(
            SchoolDocumentsContract::class,
            fn ($c): SchoolDocumentsContract => new SchoolDocumentsService(
                documents: $c->make(DocumentService::class),
                people:    $c->make(PersonDocumentService::class),
                quality:   $c->make(DataQualityService::class),
            ),
        );
    }

    /**
     * The injected clock, or the system's. The one place the fallback lives.
     *
     * @param object $c the resolving container
     */
    private function clock(object $c): ClockPort
    {
        return $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock();
    }

    /**
     * The signed-in person, as an Author.
     *
     * Refuses a guest with 401, and an identity with neither the admin nor a
     * staff role with 403. An unknown role is refused, never promoted.
     */
    private function authorFrom(Identity $identity): Author
    {
        if ($identity->isGuest()) {
            throw DocumentRefused::notAttributable('Ce registre exige une session identifiée.');
        }

        $kind = match (true) {
            $identity->hasRole('admin')                                => 'admin',
            $identity->hasRole('staff') || $identity->hasRole('reception') => 'staff',
            default                                                    => null,
        };

        if ($kind === null) {
            throw DocumentRefused::notAllowed('Ce rôle n’a pas accès au registre.');
        }

        $name = $identity->fullName !== ''
            ? $identity->fullName
            : ($identity->username !== '' ? $identity->username : $identity->userId);

        return Author::of($kind, $identity->userId, $name);
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // NOTHING. No integration event is published (module.json "emits": []),
        // and nothing is subscribed to. docs/PORT.md §6 says why for each.
    }
}
