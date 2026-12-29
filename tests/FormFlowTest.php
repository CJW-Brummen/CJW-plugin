<?php

declare(strict_types=1);

final class FormFlowTest extends CJW_TestCase
{
    private const array CONFIG = [
        'steps' => [
            'een' => [
                'fields' => [
                    [ 'key' => 'email', 'type' => 'email', 'required' => true ],
                    [ 'key' => 'email_bevestigen', 'type' => 'email', 'required' => true ],
                    [ 'key' => 'notitie', 'type' => 'textarea', 'max_length' => 5 ],
                ],
            ],
            'twee' => [ 'fields' => [ [ 'key' => 'plaats', 'type' => 'text' ] ] ],
            'drie' => [ 'type' => 'summary', 'fields' => [] ],
        ],
    ];

    private const array POST = [
        'cjw_field_email' => 'a@example.test',
        'cjw_field_email_bevestigen' => 'A@example.test',
    ];

    public function testAPostFromAnEarlierStepIsAppliedToThatStep(): void
    {
        $result = $this->next(2, [ 'cjw_wizard_step' => '0', 'cjw_field_notitie' => 'nieuw' ] + self::POST);

        $this->assertSame(1, $result['state']['step']);
        $this->assertSame('nieuw', $result['state']['data']['notitie']);
    }

    public function testAPostCannotSkipAhead(): void
    {
        $result = $this->next(0, [ 'cjw_wizard_step' => '2' ]);

        $this->assertSame(0, $result['state']['step']);
        $this->assertArrayHasKey('email', $result['errors']);
    }

    public function testATooLongAnswerIsRefusedAndALineBreakCountsOnce(): void
    {
        $this->assertSame([], $this->next(0, [ 'cjw_field_notitie' => "ab\r\ncd" ] + self::POST)['errors']);
        $this->assertArrayHasKey('notitie', $this->next(0, [ 'cjw_field_notitie' => 'abcdef' ] + self::POST)['errors']);
    }

    public function testTheConfirmationFieldMustMatch(): void
    {
        $result = $this->next(0, [ 'cjw_field_email_bevestigen' => 'b@example.test' ] + self::POST);

        $this->assertSame([ 'email_bevestigen' ], array_keys($result['errors']));
    }

    public function testTheFormCarriesItsStepAndLengthLimit(): void
    {
        ob_start();
        new CJW_Wizard_Renderer(self::CONFIG)->render([ 'step' => 0, 'data' => [] ], [], 'tok');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('name="cjw_wizard_step" value="0"', $html);
        $this->assertStringContainsString('rows="4" maxlength="5"', $html);
    }

    /**
     * @param array<string, string> $post
     *
     * @return array<string, mixed>
     */
    private function next(int $step, array $post): array
    {
        return new CJW_Wizard_Engine(self::CONFIG)->next([ 'step' => $step, 'data' => [] ], $post);
    }
    public function testAHiddenFirstStepIsSkippedByTheEngineToo(): void
    {
        $engine = new CJW_Wizard_Engine([
            'steps' => [
                'verborgen' => [ 'fields' => [], 'condition' => [ 'field' => 'x', 'operator' => 'equals', 'value' => 'ja' ] ],
                'naam' => [ 'fields' => [ [ 'type' => 'text', 'key' => 'voornaam' ] ] ],
                'einde' => [ 'fields' => [] ],
            ],
        ]);

        $result = $engine->next([ 'step' => 0, 'data' => [] ], [ 'cjw_wizard_step' => '1', 'cjw_field_voornaam' => 'Fleur' ]);

        $this->assertSame('Fleur', $result['state']['data']['voornaam'] ?? null);
        $this->assertSame(2, $result['state']['step']);
    }

    public function testDigitOnlyKeysStayStrings(): void
    {
        $config = CJW_Wizard_Config_Normalizer::normalize([
            'steps' => [ '2' => [ 'label' => '2', 'fields' => [ [ 'key' => '3', 'type' => 'text' ] ] ] ],
        ]);

        $this->assertSame([ 'step_2' ], array_keys($config['steps']));
        $this->assertSame('field_3', $config['steps']['step_2']['fields'][0]['key']);
    }
}
