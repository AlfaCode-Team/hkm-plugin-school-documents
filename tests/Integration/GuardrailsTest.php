<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolDocuments\Tests\Support\PhpSource;

/**
 * Sweeps over this plugin's own CODE, with comments stripped.
 *
 * A claim about code is measured against code. Every docblock here quotes the
 * legacy's column names and SQL on purpose, so a sweep over the raw bytes would
 * fail on the documentation it exists to encourage (PhpSource::codeOf).
 */
final class GuardrailsTest extends TestCase
{
    /** @return array<string, string> label => code, comment-stripped */
    private function code(): array
    {
        $out = [];

        foreach (PhpSource::files() as $path) {
            $out[PhpSource::label($path)] = PhpSource::codeOf($path);
        }

        return $out;
    }

    /** Files under one of the plugin's folders. */
    private function under(string $prefix): array
    {
        return array_filter($this->code(), static fn (string $label): bool => str_starts_with($label, $prefix), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> the tests directory's sources, comment-stripped */
    private function testCode(): array
    {
        $out = [];

        foreach (glob(dirname(__DIR__) . '/{Unit,Integration,Support}/*.php', GLOB_BRACE) ?: [] as $path) {
            $out[] = PhpSource::codeOf($path);
        }

        return $out;
    }

    // ── Isolation: one school per database ───────────────────────────────

    #[Test]
    public function no_school_or_tenant_column_or_scope_appears_in_source(): void
    {
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/school_id|tenant_id|SchoolScope/i', $code, $label);
        }
    }

    #[Test]
    public function no_school_or_tenant_column_appears_in_any_migration(): void
    {
        foreach (PhpSource::migrations() as $path) {
            $this->assertDoesNotMatchRegularExpression(
                '/school_id|tenant_id/i',
                PhpSource::codeOf($path),
                basename($path),
            );
        }
    }

    // ── Identity and configuration ───────────────────────────────────────

    #[Test]
    public function no_superglobal_is_read(): void
    {
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression(
                '/\$_(SESSION|POST|GET|SERVER|COOKIE|FILES|ENV|REQUEST)\b|\$GLOBALS\b/',
                $code,
                $label,
            );
        }
    }

    #[Test]
    public function no_session_is_started_or_resumed(): void
    {
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/session_(start|id|status)\s*\(/', $code, $label);
        }
    }

    #[Test]
    public function no_environment_variable_is_read(): void
    {
        // module.json "config" is empty, so any read is a read the boot does not validate.
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/\b(env|getenv|putenv)\s*\(/', $code, $label);
        }

        $this->assertSame([], json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/module.json'), true)['config']);
    }

    #[Test]
    public function no_static_property_is_declared_in_any_source_file(): void
    {
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/\b(public|private|protected)\s+static\s+(?!function)/', $code, $label);
        }
    }

    // ── SQL ──────────────────────────────────────────────────────────────

    #[Test]
    public function no_statement_selects_star(): void
    {
        foreach ($this->under('Infrastructure/') as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/SELECT\s+\*/i', $code, $label);
        }
    }

    #[Test]
    public function no_double_quoted_or_heredoc_sql_interpolates_a_variable(): void
    {
        // Only double-quoted strings and heredocs interpolate. A variable inside
        // one of those that also holds SQL is the injection surface this sweep closes.
        foreach ($this->code() as $label => $code) {
            $tokens = token_get_all('<?php ' . $code);
            $inside = false;
            $dirty  = false;
            $hasSql = false;

            foreach ($tokens as $t) {
                if ($t === '"' || (is_array($t) && $t[0] === T_START_HEREDOC)) {
                    $inside = true;
                    $dirty = false;
                    $hasSql = false;
                    continue;
                }

                if ($inside && ($t === '"' || (is_array($t) && $t[0] === T_END_HEREDOC))) {
                    if ($dirty && $hasSql) {
                        $this->fail("{$label} interpolates a variable into SQL");
                    }
                    $inside = false;
                    continue;
                }

                if ($inside && is_array($t)) {
                    if ($t[0] === T_VARIABLE || $t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                        $dirty = true;
                    }

                    if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|FROM|VALUES)\b/i', $t[1])) {
                        $hasSql = true;
                    }
                }
            }

            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function every_interpolated_limit_is_cast_and_clamped(): void
    {
        $code = PhpSource::codeOf(dirname(__DIR__, 2) . '/Infrastructure/Persistence/DocumentRepository.php');

        // The clamp moved into the one shared helper, so the repository must CALL
        // it for both LIMIT and OFFSET. The helper's own clamp is pinned in
        // DocumentFilter (see test below).
        $this->assertMatchesRegularExpression('/\\$limit\\s*=\\s*DocumentFilter::clampLimit\\(/', $code);
        $this->assertMatchesRegularExpression('/\\$offset\\s*=\\s*DocumentFilter::clampOffset\\(/', $code);
        $this->assertSame(1, preg_match_all("/LIMIT\\s*'\\s*\\.\\s*\\\$limit/", $code), 'one interpolated LIMIT, and it is the clamped one');
        $this->assertSame(1, preg_match_all("/OFFSET\\s*'\\s*\\.\\s*\\\$offset/", $code), 'one interpolated OFFSET, and it is the clamped one');

        $filter = PhpSource::codeOf(dirname(__DIR__, 2) . '/API/DTO/DocumentFilter.php');
        $this->assertMatchesRegularExpression('/max\\(\\s*1\\s*,\\s*min\\(\\s*self::MAX_LIMIT\\s*,/', $filter, 'the one page-size clamp, 1..MAX_LIMIT');
        $this->assertMatchesRegularExpression('/max\\(\\s*0\\s*,\\s*\\$offset\\s*\\)/', $filter, 'an offset is never negative');
    }

    // ── Vendor exceptions and layering ───────────────────────────────────

    #[Test]
    public function a_vendor_exception_is_caught_only_inside_the_persistence_layer(): void
    {
        foreach ($this->code() as $label => $code) {
            if (str_contains($label, 'Infrastructure/Persistence/')) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/\\\\?PDOException/', $code, "{$label} names a vendor exception");
        }
    }

    #[Test]
    public function every_vendor_catch_in_the_persistence_layer_throws_a_framework_exception(): void
    {
        foreach ($this->under('Infrastructure/Persistence/') as $label => $code) {
            $offset = 0;

            while (($pos = strpos($code, 'catch (\PDOException', $offset)) !== false) {
                $block = substr($code, $pos, 400);
                $this->assertMatchesRegularExpression('/throw new (RepositoryException|IntegrityViolation)/', $block, $label);
                $offset = $pos + 1;
            }
        }
    }

    #[Test]
    public function domain_imports_only_its_own_namespace_and_the_one_kernel_marker(): void
    {
        $allowed = [
            'Plugins\\SchoolDocuments\\Domain\\',
            'AlfacodeTeam\\PhpServicePlatform\\Kernel\\Events\\Contracts\\DomainEventContract',
        ];

        foreach ($this->under('Domain/') as $label => $code) {
            preg_match_all('/^use\s+([^;]+);/m', $code, $m);

            foreach ($m[1] as $import) {
                $ok = false;

                foreach ($allowed as $prefix) {
                    if (str_starts_with($import, $prefix)) {
                        $ok = true;
                    }
                }

                $this->assertTrue($ok, "{$label} imports {$import}");
            }
        }
    }

    #[Test]
    public function domain_never_reaches_up_into_application_infrastructure_or_api(): void
    {
        foreach ($this->under('Domain/') as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/Plugins\\\\SchoolDocuments\\\\(Application|Infrastructure|API)\\\\/', $code, $label);
        }
    }

    #[Test]
    public function no_request_or_response_is_used_below_the_controller_layer(): void
    {
        foreach ($this->code() as $label => $code) {
            if (str_contains($label, 'Infrastructure/Http/')) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/\b(Request|Response)\s+\$|\bKernel\\\\Http\\\\(Request|Response)\b|\bResponse::/', $code, $label);
        }
    }

    // ── Filesystem and storage ───────────────────────────────────────────

    #[Test]
    public function no_path_taking_filesystem_call_exists_outside_the_upload_adapter(): void
    {
        $calls = 'file_get_contents|file_put_contents|fopen|unlink|readfile|is_file|file_exists|mkdir|rename|copy|glob|scandir|opendir|move_uploaded_file|filesize|tempnam|touch|realpath';

        foreach ($this->code() as $label => $code) {
            if ($label === 'Infrastructure/Http/UploadStreams.php') {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/(?<![\w>:])(' . $calls . ')\s*\(/', $code, $label);
        }
    }

    #[Test]
    public function the_upload_adapter_opens_exactly_one_path_and_it_is_the_upload_temp_file(): void
    {
        $code = PhpSource::codeOf(dirname(__DIR__, 2) . '/Infrastructure/Http/UploadStreams.php');

        $this->assertSame(1, preg_match_all('/\bfopen\s*\(/', $code), 'one fopen');
        $this->assertStringContainsString('fopen($file->tempPath()', $code);
    }

    #[Test]
    public function no_seek_or_stat_touches_a_stream_the_storage_handed_back(): void
    {
        // fseek/fstat on a readStream() handle silently send a whole object on S3 (RangeReadableStorage).
        foreach ($this->under('Application/') as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/(?<![\w>:])(fseek|fstat|ftell)\s*\(/', $code, $label);
        }

        $this->assertDoesNotMatchRegularExpression(
            '/(?<![\w>:])(fseek|fstat|ftell)\s*\(/',
            PhpSource::codeOf(dirname(__DIR__, 2) . '/Infrastructure/Http/StreamedFile.php'),
        );
    }

    // ── Clock ────────────────────────────────────────────────────────────

    #[Test]
    public function no_database_clock_or_wall_clock_literal_is_used(): void
    {
        // The injected ClockPort is the only source of "now". NOW(), CURDATE() and friends
        // read the database's zone; date()/time() read the server's.
        foreach ($this->code() as $label => $code) {
            $this->assertDoesNotMatchRegularExpression(
                // Case-sensitive for the SQL functions: `->now()` is ClockPort's method, not NOW().
                '/\b(NOW\s*\(|CURDATE\s*\(|CURRENT_TIMESTAMP|CURRENT_DATE|UTC_TIMESTAMP)|(?<![\w>:])(?<!function )(date|time|strtotime)\s*\(|\'(now|today)\'/',
                $code,
                $label,
            );
        }
    }

    #[Test]
    public function the_system_clock_is_named_in_the_provider_only(): void
    {
        foreach ($this->code() as $label => $code) {
            if ($label === 'Provider.php') {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/SystemClock/', $code, $label);
        }
    }

    // ── Logging ──────────────────────────────────────────────────────────

    #[Test]
    public function a_log_context_carries_the_exception_class_and_nothing_else(): void
    {
        // A message may carry SQL, a path or a storage key. The class name is safe.
        foreach ($this->code() as $label => $code) {
            preg_match_all("/->(error|warning|info|debug|notice|critical)\\(\\s*'[^']+'\\s*,\\s*\\[([^\\]]*)\\]/", $code, $m);

            foreach ($m[2] as $ctx) {
                $this->assertSame("'exception' => \$e::class", trim($ctx), $label);
            }
        }
    }

    // ── Tests ────────────────────────────────────────────────────────────

    #[Test]
    public function no_test_catches_throwable_around_an_assertion(): void
    {
        // Catching \Throwable swallows PHPUnit's AssertionFailedError, and the test passes
        // with the behaviour it tested deleted.
        // Tokens, not a regex: a string that quotes "catch (Throwable" is not a catch.
        foreach ($this->testCode() as $code) {
            $tokens = token_get_all($code);

            foreach ($tokens as $i => $t) {
                if (!is_array($t) || $t[0] !== T_CATCH) {
                    continue;
                }

                $clause = '';

                for ($j = $i + 1; $j < count($tokens) && $tokens[$j] !== ')'; $j++) {
                    $clause .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                }

                $this->assertDoesNotMatchRegularExpression('/\\\\?Throwable/', $clause, 'a test catches Throwable');
            }
        }
    }

    // ── Migrations ───────────────────────────────────────────────────────

    #[Test]
    public function every_migration_has_a_matching_down(): void
    {
        foreach (PhpSource::migrations() as $path) {
            $this->assertStringContainsString('function down(', (string) file_get_contents($path), basename($path));
        }
    }

    #[Test]
    public function no_migration_takes_a_float_for_money_or_a_foreign_key(): void
    {
        foreach (PhpSource::migrations() as $path) {
            $code = PhpSource::codeOf($path);

            $this->assertDoesNotMatchRegularExpression('/->(float|decimal|foreign|foreignId)\(/', $code, basename($path));
        }
    }

    // ── Shape of the composition root ────────────────────────────────────

    #[Test]
    public function the_provider_binds_the_one_connection_once_and_the_guard_on_each_default(): void
    {
        $code = PhpSource::codeOf(dirname(__DIR__, 2) . '/Provider.php');

        $this->assertSame(1, preg_match_all('/RequestConnection::class,/', $code), 'one bind of the one connection');
        $this->assertSame(2, preg_match_all('/if \(!\$container->has\(/', $code), 'StaffRecognition and OwnerRecognition are both guarded');
    }

    #[Test]
    public function the_controllers_hold_no_business_rule_of_their_own(): void
    {
        // A controller calls the contract and maps refusals. A rule in it cannot be tested
        // without HTTP. Only the upload lifecycle and the status mapping live there.
        foreach ($this->under('Infrastructure/Http/Controllers/') as $label => $code) {
            $this->assertDoesNotMatchRegularExpression('/->(execute|query|queryOne|insert|update|delete)\(/', $code, $label);
            $this->assertDoesNotMatchRegularExpression('/new (Document|PersonDocument|DocumentFields|Reference)\b/', $code, $label);
        }
    }
}
