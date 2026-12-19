<?php

declare(strict_types=1);

namespace PHPCensor\Logging;

use SensioLabs\AnsiConverter\AnsiToHtmlConverter;

use function array_pop;
use function array_reverse;
use function array_splice;
use function count;
use function end;
use function implode;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strip_tags;
use function strtolower;

/**
 * Renders a raw build log as numbered HTML lines.
 *
 * Line numbers are calculated at render time and are not stored in the database.
 *
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class BuildLogRenderer
{
    public function render(string $log): string
    {
        if ('' === $log) {
            return '';
        }

        $converter = new AnsiToHtmlConverter(inlineStyles: false);
        $html = $converter->convert($log);

        $endsWithNewLine = str_ends_with($log, "\n") || str_ends_with($log, "\r");
        $lines = $this->splitHtmlIntoLines($html);

        if ($endsWithNewLine && count($lines) > 0 && '' === strip_tags((string) end($lines))) {
            array_pop($lines);
        }

        $rendered = [];
        foreach ($lines as $index => $line) {
            $rendered[] = sprintf(
                '<div class="build-log-line">' .
                '<span class="build-log-line-number">%d</span>' .
                '<span class="build-log-line-content">%s</span>' .
                '</div>',
                $index + 1,
                $line
            );
        }

        return implode("\n", $rendered);
    }

    /**
     * Splits HTML into lines, closing and reopening tags that span multiple lines.
     *
     * @return array<int, string>
     */
    private function splitHtmlIntoLines(string $html): array
    {
        $tokens = preg_split(
            '/(<[^>]*>|\r\n|\r|\n)/',
            $html,
            -1,
            \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY
        );

        if (false === $tokens) {
            return [$html];
        }

        $lines = [];
        $openTags = [];
        $current = '';

        foreach ($tokens as $token) {
            if ("\n" === $token || "\r" === $token || "\r\n" === $token) {
                $lines[] = $current . $this->closeTags($openTags);
                $current = $this->openTagsHtml($openTags);

                continue;
            }

            if (str_starts_with($token, '</')) {
                $this->closeTag($openTags, $token);
                $current .= $token;

                continue;
            }

            if ($this->isOpeningTag($token)) {
                $openTags[] = $token;
                $current .= $token;

                continue;
            }

            $current .= $token;
        }

        $lines[] = $current . $this->closeTags($openTags);

        return $lines;
    }

    private function isOpeningTag(string $token): bool
    {
        if (!str_starts_with($token, '<') || str_starts_with($token, '<!') || str_starts_with($token, '<?')) {
            return false;
        }

        if (str_ends_with($token, '/>')) {
            return false;
        }

        return 1 === preg_match('/^<\s*[a-zA-Z][a-zA-Z0-9:-]*/', $token);
    }

    private function closeTag(array &$openTags, string $closingTag): void
    {
        $name = $this->tagName($closingTag);
        for ($index = count($openTags) - 1; $index >= 0; --$index) {
            if ($this->tagName($openTags[$index]) === $name) {
                array_splice($openTags, $index, 1);

                break;
            }
        }
    }

    /**
     * @param array<int, string> $openTags
     */
    private function closeTags(array $openTags): string
    {
        $result = '';
        foreach (array_reverse($openTags) as $tag) {
            $result .= '</' . $this->tagName($tag) . '>';
        }

        return $result;
    }

    /**
     * @param array<int, string> $openTags
     */
    private function openTagsHtml(array $openTags): string
    {
        return implode('', $openTags);
    }

    private function tagName(string $tag): string
    {
        if (1 === preg_match('/^<\s*\/?\s*([a-zA-Z][a-zA-Z0-9:-]*)/', $tag, $matches)) {
            return strtolower($matches[1]);
        }

        return '';
    }
}
