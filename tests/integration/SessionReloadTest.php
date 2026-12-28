<?php

declare(strict_types=1);

/**
 * Reloading the form is not starting over: a parent hitting refresh at opening
 * time must not spend the hourly new-session budget.
 */
final class SessionReloadTest extends CJW_IntegrationTestCase
{
    public function tear_down(): void
    {
        $_COOKIE = [];

        parent::tear_down();
    }

    public function testReloadingTheFormDoesNotUseUpTheSessionCap(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        // What the browser sends back; headers are already sent under PHPUnit.
        $_COOKIE[ CJW_Wizard_Session::COOKIE ] = 'sessionreloadtest';
        $page = self::factory()->post->create([ 'post_type' => 'page', 'post_content' => '[cjw_wizard id="1"]' ]);
        $this->go_to(get_permalink($page));
        $GLOBALS['post'] = get_post($page);

        // Private constructor, and bootstrap_session() needs none of what it builds.
        $module = (new ReflectionClass(CJW_Form_Builder_Module::class))->newInstanceWithoutConstructor();
        $limit = (new CJW_Wizard_Guard())->sessionLimit();

        for ($i = 0; $i <= $limit; $i++) {
            $module->bootstrap_session();
        }

        // One session was started, so the rest of the budget is still there.
        $this->assertTrue((new CJW_Wizard_Guard())->mayStartSession());
    }
}
