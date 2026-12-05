<?php
namespace AdmidioPlugin\Requirements\Tests\Unit;

use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Tests\Support\AdmidioTestCase;

final class RequirementsPluginManifestTest extends AdmidioTestCase
{
    public function testManifestUsesNativePluginContract(): void
    {
        $pluginPath = dirname(__DIR__, 2);
        $plugin = Plugin::read($pluginPath);

        $this->assertTrue($plugin->isValid(), (string)$plugin->error);
        $this->assertSame('requirements', $plugin->id);
        // Any semantic version, pre-release included: the number changes with every release and is not what this test guards.
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', $plugin->version);
        // Membership, not equality: a page added later is not a regression, and losing one is.
        // The landing page of REQ-DEC-015 is decided by name and not by position - Plugin::getUrl()
        // asks whether index.php is among the pages, and getPages() sorts them - so what has to
        // hold is that index.php is still there, which import.php sorting ahead of it does not
        // change.
        $pages = $plugin->getPages();
        foreach (array('index.php', 'providers.php', 'rules.php', 'review.php', 'import.php', 'file.php') as $page) {
            $this->assertContains($page, $pages);
        }
        $normalize = static fn(?string $path): ?string => $path === null ? null : str_replace('\\', '/', $path);
        $this->assertSame(
            $normalize(realpath($pluginPath . '/src')),
            $normalize($plugin->autoload['AdmidioPlugin\\Requirements\\'] ?? null)
        );

        $access = $plugin->settings['requirements_plugin_enabled'] ?? array();
        $this->assertSame('enum', $access['type'] ?? null);
        $this->assertSame('2', $access['default'] ?? null);
        $this->assertSame(array('0', '2'), $access['values'] ?? null);

        $editPolicy = $plugin->settings['requirements_activity_owner_edit_policy'] ?? array();
        $this->assertSame('always', $editPolicy['default'] ?? null);
        $this->assertSame(array('always', 'until_submitted'), $editPolicy['values'] ?? null);

        $proration = $plugin->settings['requirements_proration_basis_default'] ?? array();
        $this->assertSame('month', $proration['default'] ?? null);
        $this->assertSame(array('month', 'day', 'week'), $proration['values'] ?? null);
    }

    /**
     * The three language files have the same keys in the same order, so a German session in the du
     * form (de) and in the Sie form (de-DE) never falls back to English, and every key built from a
     * unit exists. Finding 170: without de-DE.xml every "Deutsch (Sie)" session got English texts.
     */
    public function testLanguageFilesAreComplete(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array();
        foreach (array('en', 'de', 'de-DE') as $language) {
            preg_match_all('/<string name="([A-Z0-9_]+)"/', (string) file_get_contents($root . '/languages/' . $language . '.xml'), $matches);
            $files[$language] = $matches[1];
        }
        $this->assertSame($files['en'], $files['de']);
        $this->assertSame($files['en'], $files['de-DE']);

        foreach (array('YEAR', 'QUARTER', 'MONTH', 'WEEK') as $unit) {
            $this->assertContains('PLG_REQUIREMENTS_PERIOD_RECURRING_' . $unit, $files['en']);
            $this->assertContains('PLG_REQUIREMENTS_PERIOD_RECURRING_' . $unit . 'S', $files['en']);
        }
    }
}
