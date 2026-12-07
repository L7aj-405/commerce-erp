<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * UX-R12: the Finance feature level is presentation only.
 *
 * - No code outside the experience package and its settings screen reasons about a profile name; the interface asks for a
 *   feature id.
 * - Only the shared Inertia prop and the settings screen read the resolver: no controller, action, job, export or MCP
 *   tool can compute or refuse something because of the level.
 */
class FinanceExperienceBoundaryTest extends TestCase
{
    private const ALLOWED = [
        'app/Services/Finance/Experience/',
        'app/Actions/Settings/UpdateFinanceExperienceAction.php',
        'app/Http/Controllers/Settings/FinanceExperienceController.php',
        'app/Http/Middleware/HandleInertiaRequests.php',
        'resources/js/pages/Settings/FinanceExperience.tsx',
    ];

    public function test_nothing_else_depends_on_the_finance_feature_level(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (['app', 'routes', 'resources/js'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (! preg_match('/\.(php|tsx?)$/', $path) || str_ends_with($path, 'translations.ts')
                    || array_filter(self::ALLOWED, fn (string $allowed) => str_starts_with($path, $allowed)) !== []) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/finance_experience_profile\b(?!\'\s*=>\s*\[\'prohibited)|FinanceExperienceResolver|FinanceFeatureRegistry::(?:ESSENTIAL|STANDARD|ADVANCED|preset)|financeExperience\??\.profile\s*[!=]==/', $source)) {
                    $found[] = $path;
                }
            }
        }

        $this->assertSame([], $found);
    }
}
