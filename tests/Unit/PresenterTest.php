<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Application\Support\DocumentPresenter;
use Plugins\SchoolDocuments\Domain\Files\StoredFile;
use Plugins\SchoolDocuments\Domain\Register\Document;
use Plugins\SchoolDocuments\Domain\Register\DocumentFields;
use Plugins\SchoolDocuments\Domain\Shared\Author;

/**
 * What leaves the service for a non-administrator on a confidential letter.
 *
 * `_guard.php:87-97` blanks the body. The presenter also blanks the TEXT of a
 * note and a bin reason in the history, which the legacy never did
 * (`detail.php:39-41` says the history is never redacted). These tests pin both.
 */
final class PresenterTest extends TestCase
{
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        $this->at = new \DateTimeImmutable('2026-11-12 09:00:00');
    }

    private function confidentialLetter(): Document
    {
        $doc = Document::register(
            'DOC0123456789ABCD',
            'ENT-2026-0001',
            DocumentFields::of(
                subject: 'Dossier disciplinaire',
                description: 'Corps du courrier confidentiel',
                partyContact: '+257 79 000 000',
                note: 'Note de la direction',
                confidential: true,
                receivedOn: '2026-11-12',
            ),
            Author::of('admin', 'A-1', 'Directeur'),
            $this->at,
        );

        $doc->addNote('Texte de la note confidentielle', Author::of('admin', 'A-1'), $this->at);

        return $doc;
    }

    #[Test]
    public function a_clerk_sees_a_confidential_letter_with_its_body_blanked(): void
    {
        $view = (new DocumentPresenter())->view(
            $this->confidentialLetter(),
            [],
            null,
            Author::of('staff', 'S-7'),
            $this->at,
        );

        $this->assertTrue($view->redacted);
        $this->assertNull($view->row['description']);
        $this->assertNull($view->row['note']);
        $this->assertSame('', $view->row['party_contact']);
        $this->assertSame(1, $view->row['redacted']);
        $this->assertSame('Dossier disciplinaire', $view->row['subject'], 'the subject stays: the row must be citable');
    }

    #[Test]
    public function an_administrator_sees_everything(): void
    {
        $view = (new DocumentPresenter())->view(
            $this->confidentialLetter(),
            [],
            null,
            Author::of('admin', 'A-1'),
            $this->at,
        );

        $this->assertFalse($view->redacted);
        $this->assertSame('Corps du courrier confidentiel', $view->row['description']);
        $this->assertSame(0, $view->row['redacted']);
    }

    #[Test]
    public function a_clerk_sees_the_history_without_the_text_of_its_notes(): void
    {
        $history = [
            ['action' => 'created', 'detail' => 'Document enregistré', 'from_value' => '', 'to_value' => '', 'actor_name' => 'Directeur', 'created_at' => '2026-11-12 09:00:00'],
            ['action' => 'note', 'detail' => 'Texte de la note confidentielle', 'from_value' => '', 'to_value' => '', 'actor_name' => 'Directeur', 'created_at' => '2026-11-12 09:00:00'],
        ];

        $view = (new DocumentPresenter())->view(
            $this->confidentialLetter(),
            [],
            $history,
            Author::of('staff', 'S-7'),
            $this->at,
        );

        $this->assertSame('Document enregistré', $view->log[0]['detail'], 'an ordinary line stays readable');
        $this->assertSame('', $view->log[1]['detail'], 'the note text does not reach a clerk');
        $this->assertSame('note', $view->log[1]['action'], 'the fact that a note was made stays');
        $this->assertSame('Directeur', $view->log[1]['actor_name'], 'who did it stays');
    }

    #[Test]
    public function a_clerk_gets_no_file_list_for_a_confidential_letter(): void
    {
        $file = new StoredFile('FIL0123456789ABCD', 'DOC0123456789ABCD', 'abc.pdf', 'scan.pdf', 'application/pdf', 10, 'A-1', '2026-11-12 09:00:00');

        $view = (new DocumentPresenter())->view($this->confidentialLetter(), [$file], null, Author::of('staff', 'S-7'), $this->at);

        $this->assertSame([], $view->files);
        $this->assertSame(1, $view->row['file_count'], 'the count is still honest');
    }

    #[Test]
    public function the_stored_key_never_reaches_the_view(): void
    {
        $file = new StoredFile('FIL0123456789ABCD', 'DOC0123456789ABCD', 'documents/secret-key.pdf', 'scan.pdf', 'application/pdf', 10, 'A-1', '2026-11-12 09:00:00');

        $view = (new DocumentPresenter())->view(
            $this->confidentialLetter(),
            [$file],
            null,
            Author::of('admin', 'A-1'),
            $this->at,
        );

        $this->assertStringNotContainsString('secret-key', json_encode($view->toArray(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function an_administrator_reads_the_text_of_every_note_in_the_history(): void
    {
        $history = [
            ['action' => 'note', 'detail' => 'Texte de la note confidentielle', 'from_value' => '', 'to_value' => '', 'actor_name' => 'Directeur', 'created_at' => '2026-11-12 09:00:00'],
        ];

        $view = (new DocumentPresenter())->view($this->confidentialLetter(), [], $history, Author::of('admin', 'A-1'), $this->at);

        $this->assertSame('Texte de la note confidentielle', $view->log[0]['detail']);
    }
}
