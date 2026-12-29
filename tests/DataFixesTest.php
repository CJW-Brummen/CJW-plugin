<?php

declare(strict_types=1);

final class DataFixesTest extends CJW_TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['cjw_test_post_meta'] = [];
        $GLOBALS['cjw_test_get_posts_args'] = [];
    }

    public function testFamilyWideConsentAppliesToEveryChild(): void
    {
        $config = [ 'steps' => [ [ 'fields' => [
            [ 'key' => 'kinderen', 'type' => 'repeater', 'fields' => [
                [ 'key' => 'naam', 'role' => CJW_Wizard_Field_Roles::CHILD_NAME ],
            ] ],
            [ 'key' => 'fotos', 'role' => CJW_Wizard_Field_Roles::PHOTO_CONSENT ],
        ] ] ] ];

        $rows = CJW_Wizard_Field_Roles::childRows($config, [
            'kinderen' => [ [ 'naam' => 'Anna' ], [ 'naam' => 'Bo' ] ],
            'fotos' => '1',
        ]);

        $this->assertSame([ '1', '1' ], array_column($rows, 'photo_consent'));
    }

    public function testRetryingAfterADeadPaymentUsesANewIdempotencyKey(): void
    {
        $key = new ReflectionMethod(CJW_Wizard_Ideal::class, 'idempotencyKey');
        $first = $key->invoke(null, 7, 7250);

        update_post_meta(7, CJW_Wizard_Ideal::META_ATTEMPTS, [
            'tr_dead' => [ 'cents' => 7250, 'mode' => 'test', 'at' => time(), 'status' => 'canceled', 'url' => '' ],
        ]);

        $this->assertNotSame($first, $key->invoke(null, 7, 7250));
    }

    public function testCancelledAndTrashedChildrenAreNotCountedOrGreeted(): void
    {
        $repository = new CJW_Wizard_Submission_Repository();
        $repository->childrenWithoutConsent();
        $repository->get_for_camp_year('2026');

        foreach ($GLOBALS['cjw_test_get_posts_args'] as $query) {
            $this->assertNotContains(CJW_Wizard_Submission_Status::CANCELLED, $query['post_status']);
            $this->assertNotContains('trash', $query['post_status']);
        }
    }

    public function testARestoredRegistrationGetsItsOldStatusBack(): void
    {
        $GLOBALS['cjw_test_post_type'] = CJW_Wizard_Submission_Repository::POST_TYPE;
        $status = new CJW_Wizard_Submission_Status();

        $this->assertSame('cjw_paid', $status->untrash_status('draft', 7, 'cjw_paid'));
        $this->assertSame('cjw_new', $status->untrash_status('draft', 7, 'draft'));

        $GLOBALS['cjw_test_post_type'] = 'page';
        $this->assertSame('draft', $status->untrash_status('draft', 7, 'publish'));

        unset($GLOBALS['cjw_test_post_type']);
    }
}
