<?php

declare(strict_types=1);

require_once __DIR__ . '/../inc/form-builder/admin/class-wizard-meta-boxes.php';

final class WizardConfigSaveTest extends CJW_TestCase
{
    public function testOnlyHtmlBlockLabelsAreSanitised(): void
    {
        $config = json_decode('{"steps":[{"fields":[{"type":"html","label":"<a href=\"/x\">A & B</a><script>x</script>"},{"type":"radio","label":"< 10 & ouder","options":[{"value":"<10"}]}],"condition":{}}]}');

        $sanitize = new ReflectionMethod(CJW_Wizard_Meta_Boxes::class, 'sanitize_config');
        $boxes = new ReflectionClass(CJW_Wizard_Meta_Boxes::class)->newInstanceWithoutConstructor();
        $json = json_encode($sanitize->invoke($boxes, $config), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString('<script', $json);
        $this->assertStringContainsString('<a href=\"/x\">A & B</a>', $json);
        $this->assertStringContainsString('< 10 & ouder', $json);
        $this->assertStringContainsString('"<10"', $json);
        $this->assertStringContainsString('"condition":{}', $json);
    }
}
