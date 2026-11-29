<?php

namespace XN\Chat\Tests;

use PHPUnit\Framework\TestCase;

/** Exercise the same PHP LESS engine family as the target forum, not less.js. */
final class LessCompilerTest extends TestCase
{
    public function testCompletePluginStylesCompileWithPhpLessInLightAndDarkThemes(): void
    {
        foreach ([['#718178', '#24362b', '#08a652', '#ffffff'], ['#a0b0a8', '#e6f0ea', '#32bb70', '#17231d']] as $colors) {
            $parser = new \Less_Parser(['compress' => false]);
            $parser->parse('@muted-color:'.$colors[0].';@text-color:'.$colors[1].';@primary-color:'.$colors[2].';@body-bg:'.$colors[3].';');
            $parser->parseFile(dirname(__DIR__).'/less/forum.less');
            $css = $parser->getCss();
            self::assertStringContainsString('min(76%, 560px)', $css);
            self::assertStringContainsString('.XNC-shell', $css);
            self::assertStringContainsString('.FriendsPage', $css);
            self::assertStringNotContainsString('~"min(', $css);
        }
    }
}
