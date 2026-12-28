<?php

declare(strict_types=1);

/**
 * The confirmation goes to whatever address was typed into a public form, so
 * what it quotes back must not be usable as an advertisement.
 */
final class MailTokensTest extends CJW_TestCase
{
    public function testLinksAndLongTextAreNotMailedOnInAChildsName(): void
    {
        $config = [
            'steps' => [
                [
                    'fields' => [
                        [ 'key' => 'voornaam', 'role' => 'child_name' ],
                        [ 'key' => 'kamp', 'role' => 'camp_type' ],
                    ],
                ],
            ],
        ];

        $tokens = CJW_Mail_Tokens::registration(1, $config, [
            'voornaam' => 'Win nu https://evil.example/x www.evil.example evil.com ' . str_repeat('a', 200),
            'kamp' => 'Weekkamp (10 t/m 17 jaar) - €101',
        ]);

        $this->assertStringNotContainsString('evil', $tokens['{child_names}']);
        $this->assertLessThanOrEqual(80, mb_strlen($tokens['{child_names}']));
        $this->assertSame('Weekkamp (10 t/m 17 jaar) - €101', $tokens['{camp_choices}']);
    }
}
