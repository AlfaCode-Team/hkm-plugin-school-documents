<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Register;

/**
 * Everything a clerk may set on a register document.
 *
 * ════════════════════════════════════════════════════════════════════════════
 * REFUSED BY FIELD, NOT COERCED
 * ════════════════════════════════════════════════════════════════════════════
 *
 * The legacy coerces its way past bad input at the point of entry:
 *
 *   direction  → `incoming` for anything unknown            (documents/api/save.php:84)
 *   channel    → `physique` for anything unknown            (documents/api/save.php:93)
 *   priority   → `normale` for anything unknown             (documents/api/save.php:90)
 *   status     → `recu` for anything unknown                (documents/api/save.php:87)
 *   dates      → NULL for anything not YYYY-MM-DD           (documents/api/save.php:95-97)
 *
 * A letter typed as "urgnte" is filed as an ordinary letter, and nothing in the
 * response says so. This port refuses the value and names the field. A refusal
 * names a TYPE of input, never the content the clerk typed.
 *
 * Text fields are still truncated rather than refused, as the legacy truncates
 * them (`mb_substr(…, 0, 255)`): a long party name is a common, harmless input.
 */
final readonly class DocumentFields
{
    private function __construct(
        public Direction $direction,
        public string $type,
        public Channel $channel,
        public string $subject,
        public ?string $description,
        public string $partyName,
        public string $partyOrg,
        public string $partyContact,
        public string $department,
        public string $assignedTo,
        public string $assignedName,
        public ?\DateTimeImmutable $docDate,
        public \DateTimeImmutable $receivedOn,
        public ?\DateTimeImmutable $dueDate,
        public Priority $priority,
        public bool $confidential,
        public DocumentStatus $status,
        public bool $requiresReply,
        public string $tags,
        public ?string $note,
    ) {}

    /**
     * @param string|null $receivedOn ISO date; null means "the day it arrived",
     *                                which the caller supplies from the clock.
     * @throws \DomainException naming the field that was refused
     */
    public static function of(
        string $subject,
        Direction $direction = Direction::Incoming,
        string $type = 'Courrier',
        Channel $channel = Channel::Physique,
        ?string $description = null,
        string $partyName = '',
        string $partyOrg = '',
        string $partyContact = '',
        string $department = '',
        string $assignedTo = '',
        string $assignedName = '',
        ?string $docDate = null,
        ?string $receivedOn = null,
        ?string $dueDate = null,
        Priority $priority = Priority::Normale,
        bool $confidential = false,
        DocumentStatus $status = DocumentStatus::Recu,
        bool $requiresReply = false,
        string $tags = '',
        ?string $note = null,
    ): self {
        $s = trim($subject);

        if ($s === '') {
            throw new \DomainException("L’objet du document est requis.");
        }

        return new self(
            direction:     $direction,
            type:          self::clip(trim($type) !== '' ? trim($type) : 'Courrier', 64),
            channel:       $channel,
            subject:       self::clip($s, 255),
            description:   $description,
            partyName:     self::clip(trim($partyName), 255),
            partyOrg:      self::clip(trim($partyOrg), 255),
            partyContact:  self::clip(trim($partyContact), 255),
            department:    self::clip(trim($department), 128),
            assignedTo:    self::clip(trim($assignedTo), 64),
            assignedName:  self::clip(trim($assignedName), 255),
            docDate:       self::date('doc_date', $docDate),
            receivedOn:    self::date('received_on', $receivedOn)
                ?? throw new \DomainException("La date de réception est requise."),
            dueDate:       self::date('due_date', $dueDate),
            priority:      $priority,
            confidential:  $confidential,
            status:        $status,
            requiresReply: $requiresReply,
            tags:          self::clip(trim($tags), 255),
            note:          $note,
        );
    }

    /**
     * The same fields with a different status, a different assignment, or both.
     * Used by the entity so the workflow rule lives in one place.
     */
    public function with(
        ?DocumentStatus $status = null,
        ?string $assignedTo = null,
        ?string $assignedName = null,
    ): self {
        return new self(
            direction:     $this->direction,
            type:          $this->type,
            channel:       $this->channel,
            subject:       $this->subject,
            description:   $this->description,
            partyName:     $this->partyName,
            partyOrg:      $this->partyOrg,
            partyContact:  $this->partyContact,
            department:    $this->department,
            assignedTo:    $assignedTo ?? $this->assignedTo,
            assignedName:  $assignedName ?? $this->assignedName,
            docDate:       $this->docDate,
            receivedOn:    $this->receivedOn,
            dueDate:       $this->dueDate,
            priority:      $this->priority,
            confidential:  $this->confidential,
            status:        $status ?? $this->status,
            requiresReply: $this->requiresReply,
            tags:          $this->tags,
            note:          $this->note,
        );
    }

    /** Strict `YYYY-MM-DD`, and a real calendar date. Refuses by field name. */
    private static function date(string $field, ?string $raw): ?\DateTimeImmutable
    {
        $v = $raw === null ? '' : trim($raw);

        if ($v === '') {
            return null;
        }

        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new \DomainException("Date invalide pour le champ « {$field} » (attendu AAAA-MM-JJ).");
        }

        return $d;
    }

    private static function clip(string $text, int $max): string
    {
        return mb_substr($text, 0, $max);
    }

}
