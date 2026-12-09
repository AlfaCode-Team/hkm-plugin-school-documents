<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use AlfacodeTeam\Ground\Fakes\FrozenClock;
use AlfacodeTeam\Ground\Fakes\MigratedSqlite;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\DomainEventCollector;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\IncomingFile;
use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory;
use Plugins\SchoolDocuments\Provider;

/**
 * A migrated SQLite register, and a way to ask it for the contract AS somebody.
 *
 * Every call to {@see as()} builds a fresh kernel `CoreContainer` and
 * `ModuleContainer`, runs the REAL `Provider::register()` into it, and resolves
 * the published contract. So the flow tests exercise the same bindings a request
 * gets in production: the rebound `TransactionManager`, the author derived from
 * the identity, the `has()` guards on the unwired ports.
 *
 * One database is shared by every request made through one harness, which is
 * the point: a second request sees what the first committed.
 */
final class DocumentHarness
{
    public const TENANT = 'tenant-1';

    public readonly MigratedSqlite $db;
    public readonly FrozenClock $clock;
    public readonly MemoryStorage $storage;
    public readonly RecordingLogger $logger;
    public readonly FixedStaff $staff;
    public readonly FixedOwners $owners;

    private readonly bool $inventory;

    public function __construct(
        ?string $at = null,
        ?MemoryStorage $storage = null,
        ?FixedStaff $staff = null,
        ?FixedOwners $owners = null,
        bool $withInventory = false,
    ) {
        $this->db      = MigratedSqlite::migrated(dirname(__DIR__, 2) . '/database/tenant-template', 'documents');
        $this->clock   = new FrozenClock($at ?? '2026-11-12 09:00:00');
        $this->storage = $storage ?? new MemoryStorage();
        $this->logger  = new RecordingLogger();
        $this->staff   = $staff ?? new FixedStaff();
        $this->owners  = $owners ?? new FixedOwners();
        $this->inventory = $withInventory;
    }

    public static function admin(string $id = 'A-1', string $name = 'Directeur'): Identity
    {
        return new Identity(
            userId: $id,
            tenantId: self::TENANT,
            roles: ['admin'],
            permissions: [],
            tokenType: 'session',
            username: $name,
            email: '',
            fullName: $name,
        );
    }

    public static function clerk(string $id = 'S-7', string $name = 'Secrétaire'): Identity
    {
        return new Identity(
            userId: $id,
            tenantId: self::TENANT,
            roles: ['staff'],
            permissions: [],
            tokenType: 'session',
            username: $name,
            email: '',
            fullName: $name,
        );
    }

    /**
     * The published contract, resolved through the real Provider for one request
     * made by `$identity`.
     */
    public function as(Identity $identity, ?DatabasePort $port = null): SchoolDocumentsContract
    {
        $container = new ModuleContainer($this->core($identity, $port));
        $container->setScope('school.documents');

        (new Provider())->register($container);

        return $container->make(SchoolDocumentsContract::class);
    }

    /** The core container a request starts from: what `OnDemandLoader` would have put there. */
    public function core(Identity $identity, ?DatabasePort $port = null): CoreContainer
    {
        $core = new CoreContainer();

        $core->instance(DatabasePort::class, $port ?? $this->db);
        $core->instance(ClockPort::class, $this->clock);
        $core->instance(StoragePort::class, $this->storage);
        $core->instance(LoggerPort::class, $this->logger);
        $core->instance(Identity::class, $identity);
        $core->instance(DomainEventCollector::class, new DomainEventCollector());

        // A manager over a DIFFERENT handle, as the kernel builds it. The
        // Provider's rebind is what keeps it off this one.
        $core->instance(TransactionManager::class, new TransactionManager(new DetachedPort()));

        // Ports this module does not own. Bound in the core, so `has()` sees them
        // and the Provider leaves them alone, exactly as a project adapter would.
        $core->instance(StaffRecognition::class, $this->staff);
        $core->instance(OwnerRecognition::class, $this->owners);

        if ($this->inventory) {
            $core->instance(StoredObjectInventory::class, new MemoryInventory($this->storage));
        }

        return $core;
    }

    /**
     * A seekable upload built from bytes. The type `finfo` reports comes from
     * the bytes, not from `$name`, which is exactly what the policy relies on.
     */
    public static function upload(string $bytes, string $name = 'scan.pdf'): IncomingFile
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);

        return new IncomingFile($stream, $name, strlen($bytes));
    }

    public static function pdf(string $body = 'corps'): string
    {
        return "%PDF-1.4\n" . $body . "\n%%EOF";
    }

    public static function png(): string
    {
        // A real 1x1 PNG. finfo reads the IHDR chunk, so padding is not a PNG.
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    /** @return list<array<string, mixed>> */
    public function rows(string $table): array
    {
        return $this->db->query('SELECT * FROM ' . $table . ' ORDER BY id ASC');
    }

    public function count(string $table): int
    {
        return count($this->rows($table));
    }

    /** A register document's row by its public id. */
    public function docRow(string $documentId): ?array
    {
        return $this->db->queryOne(
            'SELECT * FROM school_documents WHERE document_id = :d',
            ['d' => $documentId],
        );
    }

    /** Advance the frozen clock. `setTo()` takes a string. */
    public function at(string $moment): void
    {
        $this->clock->setTo($moment);
    }

    public function discard(): void
    {
        $this->db->discard();
    }
}
