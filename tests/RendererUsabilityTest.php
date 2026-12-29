<?php

declare(strict_types=1);

/**
 * What a parent sees: their answers in their own words, errors they can find,
 * and inputs a phone can help with.
 */
final class RendererUsabilityTest extends CJW_TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return [
            'steps' => [
                'kinderen' => [
                    'label' => 'Kinderen',
                    'fields' => [
                        [
                            'type' => 'repeater',
                            'key' => 'kinderen',
                            'label' => 'Kind',
                            'fields' => [
                                [ 'type' => 'text', 'key' => 'voornaam', 'label' => 'Voornaam' ],
                                [ 'type' => 'date', 'key' => 'geboortedatum', 'label' => 'Geboortedatum' ],
                                [ 'type' => 'heading', 'key' => 'kop', 'label' => 'Persoonlijk' ],
                                [ 'type' => 'repeater', 'key' => 'groep_met', 'label' => 'In de groep bij', 'fields' => [ [ 'type' => 'text', 'key' => 'naam', 'label' => 'Naam' ] ] ],
                                [ 'type' => 'radio', 'key' => 'geslacht', 'label' => 'Geslacht', 'options' => [ [ 'value' => 'm', 'label' => 'Jongen' ] ] ],
                            ],
                        ],
                        [ 'type' => 'text', 'key' => 'telefoon', 'label' => 'Telefoon' ],
                        [ 'type' => 'checkbox', 'key' => 'akkoord', 'label' => 'Akkoord' ],
                    ],
                ],
                'samenvatting' => [ 'label' => 'Samenvatting', 'type' => 'summary' ],
            ],
        ];
    }

    /**
     * @param array<string, mixed>  $state
     * @param array<string, string> $errors
     */
    private function html(array $state, array $errors = []): string
    {
        ob_start();
        (new CJW_Wizard_Renderer($this->config()))->render($state, $errors, 'abc');

        return (string) ob_get_clean();
    }

    public function testTheSummaryReadsBackAnswersNotStoredValues(): void
    {
        $html = $this->html([
            'step' => 1,
            'data' => [
                'kinderen' => [ [ 'voornaam' => 'Fleur', 'geboortedatum' => '2017-03-04', 'geslacht' => 'm', 'groep_met' => 'Sam' ] ],
                'akkoord' => '1',
            ],
        ]);

        foreach ([ '<h4>Kind 1</h4>', '<dd>04-03-2017</dd>', '<dd>Jongen</dd>', '<dd>Sam</dd>', '<dd>Ja</dd>', 'value="edit_0"' ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
    }

    public function testAnErrorIsListedAndTiedToItsField(): void
    {
        $html = $this->html([ 'step' => 0, 'data' => [] ], [ 'kinderen.0.voornaam' => 'Dit veld is verplicht.' ]);

        $this->assertStringContainsString('<a href="#cjw_field_kinderen_0_voornaam">Kind 1, Voornaam: Dit veld is verplicht.</a>', $html);
        $this->assertStringContainsString('aria-describedby="cjw_field_kinderen_0_voornaam_error"', $html);
    }

    public function testInputsHelpAPhoneAndGroupsAreFieldsets(): void
    {
        $html = $this->html([ 'step' => 0, 'data' => [] ]);

        $this->assertMatchesRegularExpression('/type="tel" name="cjw_field_telefoon"[^>]*autocomplete="tel"/', $html);
        $this->assertMatchesRegularExpression('/name="cjw_field_kinderen\[0\]\[voornaam\]"[^>]*autocomplete="off"/', $html);
        $this->assertStringContainsString('<legend>Geslacht</legend>', $html);
        $this->assertStringContainsString('<button type="button" class="cjw-remove-repeater-row"', $html);
    }

    public function testHeadingsAndGroupsInsideARowAreNotTextBoxes(): void
    {
        $rows = [ [ 'voornaam' => 'Fleur', 'groep_met' => [ [ 'naam' => 'Sam' ], [ 'naam' => 'Noor' ] ] ] ];
        $html = $this->html([ 'step' => 0, 'data' => [ 'kinderen' => $rows ] ]);

        $this->assertStringContainsString('<h3>Persoonlijk</h3>', $html);
        $this->assertStringNotContainsString('[kop]', $html);
        $this->assertStringContainsString('name="cjw_field_kinderen[0][groep_met][1][naam]"', $html);
        $this->assertStringContainsString('id="repeater-kinderen_0_groep_met" data-name="cjw_field_kinderen[0][groep_met]"', $html);

        $stored = (new CJW_Wizard_Engine($this->config()))->next(
            [ 'step' => 0, 'data' => [] ],
            [ 'cjw_wizard_action' => 'next', 'cjw_field_kinderen' => $rows ]
        );
        $this->assertSame($rows[0]['groep_met'], $stored['state']['data']['kinderen'][0]['groep_met']);

        $summary = $this->html([ 'step' => 1, 'data' => [ 'kinderen' => $rows ] ]);
        $this->assertStringContainsString('<dd>Noor</dd>', $summary);
    }

    public function testEditGoesBackAndNeverAhead(): void
    {
        $engine = new CJW_Wizard_Engine($this->config());

        $back = $engine->next([ 'step' => 1, 'data' => [] ], [ 'cjw_wizard_action' => 'edit_0' ]);
        $this->assertSame(0, $back['state']['step']);

        $ahead = $engine->next([ 'step' => 0, 'data' => [] ], [ 'cjw_wizard_action' => 'edit_1' ]);
        $this->assertLessThanOrEqual(1, $ahead['state']['step']);
    }
}
