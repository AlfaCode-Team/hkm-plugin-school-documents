<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\API\Exceptions;

/**
 * Why a documents operation was refused, with the HTTP status a controller returns.
 *
 * THE STATUSES FOLLOW THE LEGACY WHERE IT HAS ONE, AND THE LEGACY'S OWN
 * `_guard.php` ANSWERS THE AUTHORISATION QUESTIONS:
 *
 *   401  no identified session                     (documents/api/_guard.php:29 — "Session expirée.")
 *   403  confidential document, or not admin       (documents/api/_guard.php:68-71, documents/api/action.php:34, :159)
 *   404  document or file absent                   (documents/api/action.php:30, documents/api/file.php:39)
 *   409  state refuses it: binned, already binned,  (documents/api/action.php:126, :144)
 *        reference taken, the log cannot be written
 *   422  the request is malformed: a missing field, a bad date, an unknown type
 *   503  the history cannot be written, so the read is refused
 *
 * A REFUSAL NAMES A TYPE OR A LENGTH, NEVER A DOCUMENT'S CONTENT. `context` may
 * carry an identifier and a field name. It must not carry a subject, a note, a
 * path, a storage key or a byte of a file.
 *
 * `$reasonCode` (not `$code`): a `readonly` property may not redeclare a
 * non-readonly property of \RuntimeException, so `$code` is fatal here.
 */
final class DocumentRefused extends \RuntimeException
{
    /** @param array<string, mixed> $context */
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly string $reasonCode,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $context */
    public static function invalid(string $message, array $context = []): self
    {
        return new self($message, 422, 'documents.invalid', $context);
    }

    public static function notFound(string $message): self
    {
        return new self($message, 404, 'documents.not_found');
    }

    public static function notAllowed(string $message): self
    {
        return new self($message, 403, 'documents.not_allowed');
    }

    public static function notAttributable(string $message): self
    {
        return new self($message, 401, 'documents.not_attributable');
    }

    /** @param array<string, mixed> $context */
    public static function conflict(string $message, string $reasonCode = 'documents.conflict', array $context = []): self
    {
        return new self($message, 409, $reasonCode, $context);
    }

    public static function unavailable(string $message): self
    {
        return new self($message, 503, 'documents.log_unavailable');
    }

    /** @return array<string, mixed> the error envelope's body */
    public function toArray(): array
    {
        return array_filter([
            'code'    => $this->reasonCode,
            'message' => $this->getMessage(),
            'context' => $this->context === [] ? null : $this->context,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
