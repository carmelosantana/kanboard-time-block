<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\TimeBlock\Plugin;
use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const CSS_ASSET = 'plugins/TimeBlock/Assets/css/timeblock.css';
    private const KIT_TOKENS = ['--muted-foreground', '--primary', '--secondary', '--secondary-foreground'];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $harborCss = self::stripComments(file_get_contents($tokens));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\h*'.preg_quote($token, '~').'\h*:~m', $harborCss);
            }
        }

        $css = self::stripComments($this->stylesheet());
        // Match the outer var() so an unknown token cannot hide behind a known nested fallback.
        $outsideFallbacks = preg_replace_callback(
            '~\bvar\(\s*(--[\w-]+)\s*,(?:[^()]++|(?<nested>\((?:[^()]++|(?&nested))*\)))*\)~',
            static fn (array $match): string => in_array($match[1], self::KIT_TOKENS, true) ? 'var()' : $match[0],
            $css
        );
        preg_match_all('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideFallbacks, $literals);
        $this->assertSame([], $literals[0], 'TimeBlock colors must be Harbor token fallbacks.');
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            ['controller' => 'DashboardController', 'action' => 'show'],
            [],
            [],
            []
        );
        $this->container['router']->dispatch();
        (new Plugin($this->container))->initialize();

        // Board cards can render outside the task view, so their badge needs sitewide CSS.
        $this->assertStringContainsString(
            self::CSS_ASSET,
            $this->container['helper']->hook->asset('css', 'template:layout:css')
        );
        $css = $this->stylesheet();
        $this->assertLessThanOrEqual(1536, strlen($css));

        preg_match_all('~([^{}]+)\{~', self::stripComments($css), $rules);
        $selectors = array_map('trim', explode(',', implode(',', $rules[1])));
        $this->assertContains('.tb-badge', $selectors);
        // The only other selectors are the task panel rules already shipped in this sheet.
        $allowed = [
            '.tb-badge',
            '.timeblock-panel .tb-current',
            '.timeblock-panel .tb-empty',
            '.timeblock-panel .tb-edit',
            '.timeblock-panel .tb-edit > summary',
            '.timeblock-panel .tb-form label',
            '.timeblock-panel .tb-form input[type="date"]',
            '.timeblock-panel .tb-form input[type="time"]',
            '.timeblock-panel .tb-actions',
            '.timeblock-panel .tb-clear-form',
        ];
        $this->assertSame([], array_values(array_diff($selectors, $allowed)), 'Unexpected sitewide selectors.');
    }

    private function stylesheet(): string
    {
        return file_get_contents(__DIR__.'/../Assets/css/timeblock.css');
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
