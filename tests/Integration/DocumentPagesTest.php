<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\API\Contracts\SchoolDocumentsContract;
use Plugins\SchoolDocuments\API\DTO\RegisterDocumentCommand;
use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;
use Plugins\SchoolDocuments\Infrastructure\Http\Pages\DocumentPages;
use Plugins\SchoolDocuments\Tests\Support\DocumentHarness;

/**
 * The props the two register pages receive, asserted on the JSON string.
 *
 * Props are serialised into the page object and sent to the browser, so what is
 * asserted is what LEAVES the server: a key that is absent from the PHP array
 * but present in the JSON would still be a leak, and a substring check on the
 * encoded page catches it.
 */
final class DocumentPagesTest extends TestCase
{
    private DocumentHarness $h;
    private SchoolDocumentsContract $admin;

    protected function setUp(): void
    {
        $this->h     = new DocumentHarness('2026-11-15 10:00:00');
        $this->admin = $this->h->as(DocumentHarness::admin());
    }

    protected function tearDown(): void
    {
        $this->h->discard();
    }

    /**
     * A stand-in for `UrlGenerator::route()`, which needs a compiled manifest.
     * The names are the real ones from module.json; the paths are the ones they compile to.
     */
    private function pages(SchoolDocumentsContract $contract): DocumentPages
    {
        return new DocumentPages($contract, static fn (string $name, array $p): string => match ($name) {
            'documents.files.show'   => '/api/documents/files/' . $p['fileId'],
            'documents.page.show'    => '/documents/' . $p['id'],
            'documents.page.register' => '/documents',
            default => throw new \LogicException("unexpected route {$name}"),
        });
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** A letter carrying every field a list must NOT show. Returns its id. */
    private function sensitiveLetter(): string
    {
        $id = $this->admin->register(RegisterDocumentCommand::fromArray([
            'subject'       => 'Contrat de transport',
            'doc_type'      => 'Contrat',
            'direction'     => 'incoming',
            'received_on'   => '2026-11-10',
            'party_name'    => 'Jean Dupont',
            'party_contact' => 'TEL-SECRET-06-00-11-22',
            'description'   => 'DESCRIPTION-SECRET-PARAGRAPHE',
            'tags'          => 'TAG-SECRET',
            'note'          => 'NOTE-SECRET-CREATION',
        ]))->id;

        $this->admin->addNote($id, 'NOTE-SECRET-REMARK');
        $this->admin->trash($id, 'MOTIF-SECRET-CORBEILLE');
        $this->admin->restore($id);
        $this->admin->attachFiles($id, [DocumentHarness::upload(DocumentHarness::pdf('contenu-scanne'), 'scan.pdf')]);

        return $id;
    }

    // ── the list ────────────────────────────────────────────────────────────

    #[Test]
    public function a_list_row_carries_only_the_whitelisted_fields(): void
    {
        $this->sensitiveLetter();

        $props = $this->pages($this->admin)->register([]);
        $row   = $props['documents'][0];

        $this->assertEqualsCanonicalizing([...DocumentPages::LIST_FIELDS, 'href'], array_keys($row));
        $this->assertSame('/documents/' . $row['document_id'], $row['href'], 'a row links by route name');
        $this->assertSame('Jean Dupont', $row['party_name'], 'who the letter is from is a list field');
        $this->assertSame(1, $row['file_count']);
    }

    #[Test]
    public function the_register_list_never_ships_a_note_a_contact_an_uploader_or_a_path(): void
    {
        $this->sensitiveLetter();

        $json = $this->json($this->pages($this->admin)->register([]));

        // Free text: the description, the notes, the reason a letter was binned.
        $this->assertStringNotContainsString('DESCRIPTION-SECRET', $json);
        $this->assertStringNotContainsString('NOTE-SECRET', $json);
        $this->assertStringNotContainsString('MOTIF-SECRET', $json);
        $this->assertStringNotContainsString('TAG-SECRET', $json);
        // A personal contact.
        $this->assertStringNotContainsString('TEL-SECRET', $json);
        // Who registered it: the administrator's name, as the identity carries it.
        $this->assertStringNotContainsString('Directeur', $json);
        $this->assertStringNotContainsString('recorded_by', $json);
        $this->assertStringNotContainsString('assigned_to', $json);
        $this->assertStringNotContainsString('trash_reason', $json);
        // A storage key, and the words that would name a path.
        $this->assertStringNotContainsString($this->h->storage->storedKeys[0], $json);
        $this->assertStringNotContainsString('stored_name', $json);
        $this->assertStringNotContainsString('storage', $json);
    }

    #[Test]
    public function the_paging_props_say_where_this_page_sits(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->admin->register(RegisterDocumentCommand::fromArray([
                'subject' => "Lettre {$i}", 'doc_type' => 'Lettre', 'direction' => 'incoming', 'received_on' => '2026-11-10',
            ]));
        }

        $first = $this->pages($this->admin)->register(['page' => '1']);
        $last  = $this->pages($this->admin)->register(['page' => '2']);

        $this->assertSame(['page' => 1, 'perPage' => 25, 'total' => 30, 'pageCount' => 2, 'hasPrevious' => false, 'hasNext' => true], $first['paging']);
        $this->assertCount(25, $first['documents']);
        $this->assertSame(['page' => 2, 'perPage' => 25, 'total' => 30, 'pageCount' => 2, 'hasPrevious' => true, 'hasNext' => false], $last['paging']);
        $this->assertCount(5, $last['documents']);
    }

    #[Test]
    public function a_page_past_the_end_is_clamped_and_the_clamp_is_what_is_echoed(): void
    {
        $this->sensitiveLetter();

        $props = $this->pages($this->admin)->register(['page' => '999999999999']);

        $this->assertSame(DocumentPages::PAGE_SIZE, $props['paging']['perPage']);
        $this->assertSame(100000, $props['paging']['page'], 'the clamped page is echoed, not the one asked for');
        $this->assertSame([], $props['documents']);
        $this->assertFalse($props['paging']['hasNext']);
    }

    #[Test]
    public function unknown_filters_are_dropped_and_echoed_as_empty_and_the_search_is_capped(): void
    {
        $props = $this->pages($this->admin)->register([
            'kind' => 'DROP TABLE',
            'view' => 'everything',
            'q'    => str_repeat('a', 150),
        ]);

        $this->assertSame(['kind' => '', 'view' => '', 'q' => str_repeat('a', 100)], $props['filters']);
    }

    #[Test]
    public function an_array_in_a_query_string_is_read_as_absent_not_as_text(): void
    {
        $props = $this->pages($this->admin)->register(['q' => ['x'], 'page' => ['2']]);

        $this->assertSame('', $props['filters']['q']);
        $this->assertSame(1, $props['paging']['page']);
    }

    // ── the single record ───────────────────────────────────────────────────

    #[Test]
    public function a_file_is_an_opaque_link_and_the_storage_key_never_leaves(): void
    {
        $id     = $this->sensitiveLetter();
        $fileId = $this->admin->documentOf($id)->files[0]['file_id'];

        $props = $this->pages($this->admin)->show($id);
        $json  = $this->json($props);

        $this->assertCount(1, $props['files']);
        $this->assertSame(
            ['file_id', 'original_name', 'mime', 'size_bytes', 'created_at', 'href'],
            array_keys($props['files'][0]),
            'a file is its metadata and a link, nothing else',
        );
        $this->assertSame('/api/documents/files/' . $fileId, $props['files'][0]['href']);
        $this->assertSame('/documents', $props['register_href'], 'the way back is a route, not a literal');
        $this->assertStringNotContainsString($this->h->storage->storedKeys[0], $json);
        $this->assertStringNotContainsString('stored_name', $json);
    }

    #[Test]
    public function the_single_record_carries_its_free_text_and_its_history(): void
    {
        $id = $this->sensitiveLetter();

        $props = $this->pages($this->admin)->show($id);

        // A single record is read on purpose, so it may carry what a list may not.
        $this->assertSame('DESCRIPTION-SECRET-PARAGRAPHE', $props['document']['description']);
        $this->assertSame('TEL-SECRET-06-00-11-22', $props['document']['party_contact']);
        $this->assertContains('NOTE-SECRET-REMARK', array_column($props['log'], 'detail'));
        $this->assertNull($props['refusal']);
        $this->assertFalse($props['redacted']);
    }

    #[Test]
    public function a_missing_document_is_named_not_rendered_as_an_empty_page(): void
    {
        $props = $this->pages($this->admin)->show('DOC-QUI-NEXISTE-PAS');

        $this->assertNull($props['document']);
        $this->assertSame([], $props['files']);
        $this->assertSame([], $props['log']);
        $this->assertNotNull($props['refusal']);
    }

    // ── refusals ────────────────────────────────────────────────────────────

    #[Test]
    public function a_refused_register_names_the_refusal_and_carries_no_summary_or_rows(): void
    {
        $contract = $this->createStub(SchoolDocumentsContract::class);
        $contract->method('listDocuments')->willThrowException(
            DocumentRefused::unavailable('Le journal d’accès ne peut pas être écrit.'),
        );

        $props = $this->pages($contract)->register([]);

        // Zeroes here would read as a quiet register. A refusal has no figures.
        $this->assertNull($props['summary']);
        $this->assertSame([], $props['documents']);
        $this->assertSame('Le journal d’accès ne peut pas être écrit.', $props['refusal']);
    }

    #[Test]
    public function a_refused_single_record_is_named_and_carries_no_document(): void
    {
        $contract = $this->createStub(SchoolDocumentsContract::class);
        $contract->method('documentOf')->willThrowException(DocumentRefused::notAllowed('Document confidentiel'));

        $props = $this->pages($contract)->show('DOC-1');

        $this->assertNull($props['document']);
        $this->assertSame('Document confidentiel', $props['refusal']);
    }

    /**
     * FACT, NOT A WISH: the contract is resolved through Provider::register(),
     * and its Author is built from the identity's ROLES. A signed-in user with
     * no admin/staff/reception role is refused while the contract is being
     * constructed, before any page prop is built. Elimu's identities have no
     * roles (see the report), so every page would hit this.
     */
    #[Test]
    public function a_signed_in_identity_with_no_documents_role_is_refused_before_any_read(): void
    {
        $identity = new Identity(userId: 'U-SANS-ROLE', tenantId: '', roles: [], permissions: [], tokenType: 'session');

        try {
            $this->h->as($identity);
            $this->fail('a role-less identity must not reach the register');
        } catch (DocumentRefused $e) {
            $this->assertSame(403, $e->status);
        }
    }

    #[Test]
    public function a_guest_is_refused_with_401_before_any_read(): void
    {
        try {
            $this->h->as(Identity::guest());
            $this->fail('a guest must not reach the register');
        } catch (DocumentRefused $e) {
            $this->assertSame(401, $e->status);
        }
    }

    // ── the route table the pages sit in ────────────────────────────────────

    #[Test]
    public function the_pages_sit_in_their_own_group_so_they_do_not_compile_under_the_api_prefix(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertArrayNotHasKey('routePrefix', $manifest, 'a module-wide prefix would root /documents under /api/documents/documents');

        $groups = [];
        foreach ($manifest['groups'] as $g) {
            $groups[$g['prefix']] = $g;
        }

        $this->assertSame(['http.pageflow'], $groups['/documents']['requires'], 'Pageflow is required by the page group only');
        $this->assertArrayNotHasKey('requires', $groups['/api/documents']);
        $this->assertSame(['auth'], $groups['/api/documents']['filters']);
        $this->assertSame(['auth'], $groups['/documents']['filters']);

        $names = [];
        foreach ($manifest['groups'] as $g) {
            foreach ($g['routes'] as $r) {
                $names[] = $r['name'];
                $this->assertDoesNotMatchRegularExpression('/:any\b/', $r['path'], 'any has no traversal guard');
            }
        }

        $this->assertSame(array_unique($names), $names, 'route names are one flat namespace');
        $this->assertContains('documents.page.register', $names);
        $this->assertContains('documents.page.show', $names);
        $this->assertContains('documents.files.show', $names, 'the file link is built from this name');
    }
}
