<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\DTO;

use Plugins\SchoolDocuments\API\Exceptions\DocumentRefused;

/**
 * The fields a clerk types on a register document.
 *
 * Built from an ARRAY, not a Request: the controller passes `$request->all()`,
 * so nothing below the controller layer sees an HTTP object. Keys are the
 * legacy's form field names (`documents/api/save.php:80-136`), so a client written against
 * the legacy keeps working.
 *
 * Every value is a string, bool or null here. Enum membership and date shape
 * are checked by the Domain, which names the refused field.
 */
final readonly class RegisterDocumentCommand
{
    private function __construct(
        public string $direction,
        public string $docType,
        public string $channel,
        public string $subject,
        public ?string $description,
        public string $partyName,
        public string $partyOrg,
        public string $partyContact,
        public string $department,
        public string $assignedTo,
        public ?string $docDate,
        public ?string $receivedOn,
        public ?string $dueDate,
        public string $priority,
        public bool $confidential,
        public string $status,
        public bool $requiresReply,
        public string $tags,
        public ?string $note,
    ) {}

    /** @param array<string, mixed> $in */
    public static function fromArray(array $in): self
    {
        $text = static function (string $key) use ($in): string {
            $v = $in[$key] ?? '';

            if (is_array($v) || is_object($v)) {
                throw DocumentRefused::invalid("Le champ « {$key} » doit être une valeur simple.", ['field' => $key]);
            }

            return trim((string) $v);
        };

        $optional = static function (string $key) use ($in): ?string {
            $v = $in[$key] ?? null;

            if ($v === null) {
                return null;
            }

            if (is_array($v) || is_object($v)) {
                throw DocumentRefused::invalid("Le champ « {$key} » doit être une valeur simple.", ['field' => $key]);
            }

            return (string) $v;
        };

        return new self(
            direction:     $text('direction') !== '' ? $text('direction') : 'incoming',
            docType:       $text('doc_type'),
            channel:       $text('channel') !== '' ? $text('channel') : 'physique',
            subject:       $text('subject'),
            description:   $optional('description'),
            partyName:     $text('party_name'),
            partyOrg:      $text('party_org'),
            partyContact:  $text('party_contact'),
            department:    $text('department'),
            assignedTo:    $text('assigned_to'),
            docDate:       $optional('doc_date'),
            receivedOn:    $optional('received_on'),
            dueDate:       $optional('due_date'),
            priority:      $text('priority') !== '' ? $text('priority') : 'normale',
            confidential:  self::flag($in['confidential'] ?? false),
            status:        $text('status') !== '' ? $text('status') : 'recu',
            requiresReply: self::flag($in['requires_reply'] ?? false),
            tags:          $text('tags'),
            note:          $optional('note'),
        );
    }

    /** The legacy's `!empty()`, which treats "0" and "false" as true (documents/api/save.php:132). Here only the explicit truthy spellings count. */
    private static function flag(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }

        return in_array(strtolower(trim((string) $v)), ['1', 'true', 'on', 'yes', 'oui'], true);
    }
}
