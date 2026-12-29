<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CJW_Wizard_Renderer
{
    /**
     * Error key for something wrong with the form as a whole, not with a field.
     */
    public const string FORM_ERROR_KEY = 'cjw_form';

    /**
     * Holds the configuration being rendered.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        private array $config,
        /**
         * Whether the viewer may edit this form.
         *
         * Decided by the caller, which is the only place that knows both the
         * form id and the current user. All it changes is whether the
         * "form unavailable" notice carries its technical reason: a parent
         * gets the short version, the person who can fix it gets the cause.
         */
        private bool $mayEdit = false
    ) {
        $this->config = cjw_localize_value($config);
    }

    /**
     * Renders the current step of the wizard.
     *
     * @param array                $state  Current wizard state.
     * @param array<string,string> $errors Validation errors.
     * @param string               $token  Current session token.
     * @param array<string, mixed> $state
     */
    public function render(array $state, array $errors = [], string $token = '', string $trapFields = ''): void
    {
        $stepKeys = array_keys($this->config['steps'] ?? []);
        $stepIndex = max(0, (int) ($state['step'] ?? 0));
        $stepKey = $stepKeys[ $stepIndex ] ?? null;
        $stateData = is_array($state['data'] ?? null) ? $state['data'] : [];
        $visibleStepKeys = CJW_Wizard_Conditions::getVisibleStepKeys($this->config, $stateData);

        echo '<div class="cjw-wizard-container" id="cjw-wizard">';

        // A form with no steps is not a finished form. Both used to arrive
        // here as $stepKey === null and take the success branch, which is how
        // a mistyped shortcode id came to tell a parent their registration had
        // succeeded. "Nothing to render" and "past the last step" are now
        // answered separately, and only the second one is good news.
        if ($stepKeys === []) {
            echo wp_kses_post(CJW_Wizard_Unavailable::notice(
                $this->mayEdit ? CJW_Wizard_Unavailable::detailNoSteps() : ''
            ));
            echo '</div>';
            return;
        }

        // Before the visibility check on purpose. Being past the last step is
        // a fact about the stored step, and a parent coming back from iDEAL
        // arrives with no answers in hand -- so a form whose first step is
        // conditional would otherwise greet them with "niets in te vullen"
        // instead of their own confirmation.
        if ($stepKey === null) {
            $this->renderComplete($token, $state['completion'] ?? []);
            echo '</div>';
            return;
        }

        if ($visibleStepKeys === []) {
            echo wp_kses_post(CJW_Wizard_Unavailable::notice(
                $this->mayEdit ? CJW_Wizard_Unavailable::detailNoVisibleSteps() : ''
            ));
            echo '</div>';
            return;
        }

        $step = $this->config['steps'][ $stepKey ] ?? [];

        if (! CJW_Wizard_Conditions::isVisible($step, $stateData)) {
            // The state points at a step this data hides. Mid-form the engine
            // has already skipped it, so this is reached on the opening render
            // of a form whose first step is conditional -- and answering that
            // with the success screen was the second way this wizard congratulated
            // somebody who had filled in nothing. Move forward to the first step
            // that is actually visible; only when none is left is the form done.
            $stepKey = $this->firstVisibleStepFrom($stepIndex, $stepKeys, $visibleStepKeys);

            if ($stepKey === null) {
                $this->renderComplete($token, $state['completion'] ?? []);
                echo '</div>';
                return;
            }

            $step = $this->config['steps'][ $stepKey ] ?? [];
        }

        $visibleStepPosition = array_search($stepKey, $visibleStepKeys, true);
        $stepNumber = $visibleStepPosition === false ? 1 : $visibleStepPosition + 1;
        $stepCount = max(1, count($visibleStepKeys));
        $settings = $this->getSettings();
        $hasPrevious = $stepNumber > 1 && ! empty($settings['show_previous_button']);
        $isSummary = (($step['type'] ?? 'default') === 'summary');

        $this->renderProgressBar($stepNumber, $stepCount);

        echo '<div class="cjw-wizard-step" id="cjw-step-' . esc_attr($stepKey) . '">';
        echo '<h2>' . esc_html((string) ($step['label'] ?? $stepKey)) . '</h2>';
        echo '<form method="post" action="' . esc_url($this->getFormActionUrl($token)) . '" class="cjw-wizard-form">';
        echo '<input type="hidden" name="cjw_wizard_token" value="' . esc_attr($token) . '">';
        wp_nonce_field('cjw_wizard_submit_' . $token, 'cjw_wizard_nonce');
        echo '<input type="hidden" name="cjw_wizard_step" value="' . absint(array_search($stepKey, $stepKeys, true)) . '">';

        // Anti-abuse hidden fields, pre-escaped by CJW_Wizard_Guard::trapFields().
        // Passed in rather than built here so the renderer stays unit-testable
        // without the guard and the WordPress functions it depends on.
        if ($trapFields !== '') {
            echo wp_kses(
                $trapFields,
                [
                    'div' => [
                        'class' => [],
                        'aria-hidden' => [],
                        'style' => [],
                    ],
                    'label' => [ 'for' => [] ],
                    'input' => [
                        'type' => [],
                        'id' => [],
                        'name' => [],
                        'value' => [],
                        'tabindex' => [],
                        'autocomplete' => [],
                    ],
                ]
            );
        }

        // Enter presses the first submit button in the form, so "next" has to
        // come before "previous" and before the summary's edit buttons.
        if ($hasPrevious || $isSummary) {
            echo '<button type="submit" name="cjw_wizard_action" value="next" class="cjw-default-action" tabindex="-1" aria-hidden="true"></button>';
        }

        $this->renderErrorSummary($errors);

        if ($isSummary) {
            $this->renderSummary($stateData);
        } else {
            foreach (($step['fields'] ?? []) as $field) {
                $this->renderComponent($field, $stateData, $errors);
            }
        }

        // The last step is where the complete button is, so it is where the
        // parent is told what happens to what they just typed.
        if ($stepNumber === $stepCount) {
            $this->renderPrivacyConsent(
                ! empty($state['consent']),
                isset($errors[ CJW_Wizard_Privacy_Consent::ERROR_KEY ])
                    ? (string) $errors[ CJW_Wizard_Privacy_Consent::ERROR_KEY ]
                    : null
            );
        }

        echo '<div class="cjw-wizard-actions">';

        if ($hasPrevious) {
            // Going back must not be refused because this step is not filled in.
            echo '<button type="submit" name="cjw_wizard_action" value="previous" formnovalidate class="button">' . esc_html((string) $settings['previous_label']) . '</button>';
        }

        echo '<button type="submit" name="cjw_wizard_action" value="next" class="button button-primary">'
            . esc_html((string) ($isSummary ? $settings['complete_label'] : $settings['submit_label']))
            . '</button>';
        echo '</div>'; // actions
        echo '</form>';
        echo '</div>'; // step
        echo '</div>'; // container
    }

    /**
     * The privacy text and the tick that has to go with it.
     *
     * @param bool        $checked Whether the parent has already ticked it.
     * @param string|null $error   Why the last attempt was refused, if it was.
     */
    private function renderPrivacyConsent(bool $checked, ?string $error): void
    {
        if (! CJW_Wizard_Privacy_Consent::isRequired($this->config)) {
            return;
        }

        $id = 'cjw-privacy-consent';
        $errorId = $id . '-error';

        echo '<div class="cjw-wizard-privacy' . ($error !== null ? ' cjw-wizard-privacy--invalid' : '') . '">';
        echo '<div class="cjw-wizard-privacy__text">' . wp_kses_post(CJW_Privacy_Notice::text()) . '</div>';

        printf(
            '<label class="cjw-wizard-privacy__consent" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1" required%3$s%4$s><span>%5$s</span></label>',
            esc_attr($id),
            esc_attr(CJW_Wizard_Privacy_Consent::FIELD),
            $checked ? ' checked' : '',
            $error !== null ? ' aria-describedby="' . esc_attr($errorId) . '"' : '',
            esc_html(CJW_Privacy_Notice::consentLabel())
        );

        if ($error !== null) {
            printf(
                '<p class="cjw-wizard-privacy__error" id="%s">%s</p>',
                esc_attr($errorId),
                esc_html($error)
            );
        }

        echo '</div>';
    }

    /**
     * The first visible step at or after a position, or null when the state
     * has moved past every step this data leaves visible.
     *
     * @param array<int, string> $stepKeys        Every step key, in order.
     * @param array<int, string> $visibleStepKeys The subset currently visible.
     */
    private function firstVisibleStepFrom(int $from, array $stepKeys, array $visibleStepKeys): ?string
    {
        foreach ($stepKeys as $index => $key) {
            if ($index >= $from && in_array($key, $visibleStepKeys, true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Renders the completion state.
     *
     * A tick and one editable sentence is not proof. A parent who has just
     * typed their child's allergies into a website wants to know it landed:
     * a number they can quote on the phone, the address that was written to,
     * and -- when the mail did not go out -- to be told so here rather than
     * discovering it by waiting for an inbox that stays empty. The
     * registration itself is safely stored in every one of these cases; only
     * the mail about it can fail, and saying so is what keeps the screen
     * honest.
     *
     * @param array<string, mixed> $completion Details recorded when the
     *                                         submission was stored. Empty for
     *                                         a session that finished before
     *                                         this existed.
     */
    private function renderComplete(string $token, array $completion = []): void
    {
        $settings = $this->getSettings();
        $submission = (int) ($completion['submission'] ?? 0);
        $email = (string) ($completion['email'] ?? '');
        $mail = (string) ($completion['mail'] ?? '');
        $payUrl = (string) ($completion['pay_url'] ?? '');
        $outstanding = (int) ($completion['outstanding'] ?? 0);
        $awaitingPayment = $payUrl !== '' && $outstanding > 0;

        echo '<div class="cjw-wizard-complete">';

        // A registration that still has to be paid is stored but not finished,
        // and saying "Gelukt!" over the top of a payment request is how a
        // parent closes the tab believing they are done.
        if ($awaitingPayment) {
            echo '<h2>' . esc_html__('Nog één stap: betalen', 'cjw') . '</h2>';
            echo '<p>' . esc_html__(
                'Je inschrijving staat klaar. Rond hem af door te betalen met iDEAL; daarna is hij definitief.',
                'cjw'
            ) . '</p>';
        } else {
            echo '<div class="success-icon dashicons dashicons-yes-alt"></div>';
            echo '<h2>' . esc_html__('Gelukt!', 'cjw') . '</h2>';
            echo '<p>' . nl2br(esc_html((string) $settings['success_message'])) . '</p>';
        }

        if ($submission > 0) {
            echo '<p class="cjw-wizard-complete__reference">' . sprintf(
                /* translators: %s: registration number. */
                esc_html__('Je inschrijfnummer is %s. Noem dit nummer als je ons over deze inschrijving mailt of belt.', 'cjw'),
                '<strong>' . esc_html((string) $submission) . '</strong>'
            ) . '</p>';
        }

        if ($awaitingPayment) {
            printf(
                '<p class="cjw-wizard-complete__pay"><a class="button button-primary cjw-wizard-pay" href="%1$s">%2$s</a></p>',
                esc_url($payUrl),
                esc_html(sprintf(
                    /* translators: %s: amount to pay. */
                    __('Betaal %s met iDEAL', 'cjw'),
                    CJW_Wizard_Payments::formatAmount($outstanding)
                ))
            );

            echo '<p class="cjw-wizard-complete__pay-note">' . esc_html__(
                'Lukt het nu niet? Je krijgt deze betaallink ook per mail, en die blijft werken.',
                'cjw'
            ) . '</p>';
        }

        echo wp_kses_post($this->confirmationLine($mail, $email));

        // No "begin opnieuw" while a payment is waiting: it resets the session
        // and reads, at that moment, as the way to get out of paying.
        if (! $awaitingPayment) {
            echo '<div class="cjw-wizard-actions" style="justify-content: center; border:none; padding:0;">';
            echo '<a href="' . esc_url($this->getResetUrl($token)) . '" class="button">' . esc_html__('Opnieuw beginnen', 'cjw') . '</a>';
            echo '</div>';
        }
        echo '</div>';
    }

    /**
     * What the success screen says about the confirmation mail.
     *
     * Silent when the form does not send one: promising nothing and saying
     * nothing is consistent, and "we hebben geen mail gestuurd" would only
     * worry somebody who was never expecting one.
     */
    private function confirmationLine(string $result, string $email): string
    {
        if ($result === CJW_Wizard_Submission_Confirmation::SENT && $email !== '') {
            return '<p class="cjw-wizard-complete__mail">' . sprintf(
                /* translators: %s: the parent's own e-mail address. */
                esc_html__('We hebben een bevestiging gestuurd naar %s. Niets ontvangen? Kijk ook even in je spam.', 'cjw'),
                '<strong>' . esc_html($email) . '</strong>'
            ) . '</p>';
        }

        if ($result === CJW_Wizard_Submission_Confirmation::DEFERRED) {
            return '<p class="cjw-wizard-complete__mail">'
                . esc_html__('Zodra je betaling binnen is, krijg je de bevestiging per mail.', 'cjw')
                . '</p>';
        }

        if ($result === CJW_Wizard_Submission_Confirmation::FAILED) {
            return '<p class="cjw-wizard-complete__mail cjw-wizard-complete__mail--failed">'
                . esc_html__(
                    'Je inschrijving is opgeslagen, maar het versturen van de bevestigingsmail lukte niet. Je hoeft niets opnieuw te doen: we hebben hier zelf bericht van gekregen en nemen contact met je op.',
                    'cjw'
                ) . '</p>';
        }

        return '';
    }

    /**
     * Renders the progress indicator.
     */
    private function renderProgressBar(int $stepNumber, int $stepCount): void
    {
        $percent = (($stepNumber - 1) / $stepCount) * 100;

        echo '<div class="cjw-wizard-progress">';
        echo '<div class="cjw-wizard-progress-bar" style="width: ' . esc_attr((string) $percent) . '%;"></div>';
        echo '</div>';
        echo '<div class="cjw-wizard-step-label">'
            . sprintf(
                /* translators: 1: current step number, 2: total visible step count. */
                esc_html__('Stap %1$d van %2$d', 'cjw'),
                absint($stepNumber),
                absint($stepCount)
            )
            . '</div>';
    }

    /**
     * What was filled in, step by step, with a way back to each step.
     *
     * @param array<string, mixed> $data Current wizard data.
     */
    private function renderSummary(array $data): void
    {
        $visible = CJW_Wizard_Conditions::getVisibleStepKeys($this->config, $data);
        $index = -1;

        echo '<div class="cjw-wizard-summary">';

        foreach (($this->config['steps'] ?? []) as $stepKey => $step) {
            ++$index;

            if (($step['type'] ?? 'default') === 'summary' || ! in_array((string) $stepKey, array_map('strval', $visible), true)) {
                continue;
            }

            $label = (string) ($step['label'] ?? $stepKey);

            echo '<section class="cjw-summary-step"><h3>' . esc_html($label) . '</h3>';
            printf(
                '<button type="submit" name="cjw_wizard_action" value="edit_%1$d" formnovalidate class="button cjw-summary-edit">%2$s<span class="screen-reader-text"> %3$s</span></button>',
                absint($index),
                esc_html__('Wijzig', 'cjw'),
                esc_html($label)
            );
            $this->renderSummaryFields($step['fields'] ?? [], $data);
            echo '</section>';
        }

        echo '</div>';
    }

    /**
     * One definition list for a set of fields; repeater rows get their own.
     *
     * @param array<int, array<string, mixed>> $fields
     * @param array<string, mixed>             $data
     */
    private function renderSummaryFields(array $fields, array $data): void
    {
        $open = false;

        foreach ($fields as $field) {
            $type = (string) ($field['type'] ?? 'text');
            $key = (string) ($field['key'] ?? '');

            if ($key === '' || in_array($type, [ 'heading', 'html' ], true) || ! CJW_Wizard_Conditions::isVisible($field, $data)) {
                continue;
            }

            // A group nested inside a row is filled in as one text box, so it is stored as a string.
            if ($type === 'repeater' && ! is_string($data[ $key ] ?? null)) {
                if ($open) {
                    echo '</dl>';
                    $open = false;
                }

                $number = 0;

                foreach ((is_array($data[ $key ] ?? null) ? $data[ $key ] : []) as $row) {
                    if (! is_array($row) || array_filter($row) === []) {
                        continue;
                    }

                    ++$number;
                    echo '<h4>' . esc_html(($field['label'] ?? $key) . ' ' . $number) . '</h4>';
                    $this->renderSummaryFields($field['fields'] ?? [], [ ...$data, ...$row ]);
                }

                continue;
            }

            $text = $this->summaryValue($field, $data[ $key ] ?? null);

            if ($text !== '') {
                if (! $open) {
                    echo '<dl>';
                    $open = true;
                }

                echo '<dt>' . esc_html((string) ($field['label'] ?? $key)) . '</dt><dd>' . nl2br(esc_html($text)) . '</dd>';
            }

            // Questions that only appear under the chosen radio option.
            foreach (($type === 'radio' ? ($field['options'] ?? []) : []) as $option) {
                $option = $this->normalizeRadioOption($option);

                if ($option['fields'] !== [] && $option['value'] === ($data[ $key ] ?? null)) {
                    if ($open) {
                        echo '</dl>';
                        $open = false;
                    }

                    $this->renderSummaryFields($option['fields'], $data);
                }
            }
        }

        if ($open) {
            echo '</dl>';
        }
    }

    /**
     * A stored answer as the parent would say it, not as it is kept.
     *
     * @param array<string, mixed> $field
     */
    private function summaryValue(array $field, mixed $value): string
    {
        $type = (string) ($field['type'] ?? 'text');

        if ($type === 'checkbox') {
            return $value === '1' ? __('Ja', 'cjw') : __('Nee', 'cjw');
        }

        if ($type === 'radio' || $type === 'checkbox_group') {
            $labels = [];

            foreach (($field['options'] ?? []) as $option) {
                $labels[ $this->normalizeCheckboxOption($option)['value'] ] = $this->normalizeCheckboxOption($option)['label'];
            }

            return implode(', ', array_map(
                static fn(mixed $chosen): string => (string) ($labels[ (string) $chosen ] ?? $chosen),
                array_filter((array) $value, 'is_scalar')
            ));
        }

        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($type === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $date) === 1) {
            return "{$date[3]}-{$date[2]}-{$date[1]}";
        }

        return $text;
    }

    /**
     * Everything that went wrong, in one place, each line a link to its field.
     *
     * @param array<string, string> $errors
     */
    private function renderErrorSummary(array $errors): void
    {
        if ($errors === []) {
            return;
        }

        if (isset($errors[ self::FORM_ERROR_KEY ])) {
            echo '<div class="cjw-error-summary" role="alert" tabindex="-1"><p>' . esc_html($errors[ self::FORM_ERROR_KEY ]) . '</p></div>';
            return;
        }

        $labels = $this->flattenFieldLabels($this->config['steps'] ?? []);

        echo '<div class="cjw-error-summary" role="alert" tabindex="-1">';
        echo '<p>' . esc_html__('Nog niet alles is goed ingevuld:', 'cjw') . '</p><ul>';

        foreach ($errors as $errorKey => $message) {
            $parts = explode('.', (string) $errorKey);
            $name = (string) end($parts);

            if ($errorKey === CJW_Wizard_Privacy_Consent::ERROR_KEY) {
                echo '<li><a href="#cjw-privacy-consent">' . esc_html($message) . '</a></li>';
                continue;
            }

            $id = isset($this->repeaterKeys($this->config['steps'] ?? [])[ $name ])
                ? 'repeater-' . implode('_', $parts)
                : 'cjw_field_' . implode('_', $parts);
            $label = (string) ($labels[ $name ] ?? $this->humanizeKey($name));

            // "kinderen.1.voornaam" is the second child's first name.
            if (count($parts) >= 3) {
                $label = ($labels[ $parts[0] ] ?? $parts[0]) . ' ' . ((int) $parts[1] + 1) . ', ' . $label;
            }

            echo '<li><a href="#' . esc_attr($id) . '">' . esc_html($label . ': ' . $message) . '</a></li>';
        }

        echo '</ul></div>';
    }

    /**
     * Which field keys are repeating groups, at any depth.
     *
     * @param array<int|string, mixed> $nodes Steps or fields.
     *
     * @return array<string, true>
     */
    private function repeaterKeys(array $nodes): array
    {
        $keys = [];

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'repeater') {
                $keys[ (string) ($node['key'] ?? '') ] = true;
            }

            $keys += $this->repeaterKeys($node['fields'] ?? []);
        }

        return $keys;
    }

    /**
     * Input type and autofill hint, read from the field's key.
     *
     * @return array{0: string, 1: string} Type and autocomplete value.
     */
    private function inputHints(string $key, string $type, bool $inRepeater): array
    {
        if ($type === 'text' && preg_match('/telefoon|phone|mobiel/', $key) === 1) {
            $type = 'tel';
        }

        // Repeated rows are the children: the browser only knows the parent.
        if ($inRepeater) {
            return [ $type, 'off' ];
        }

        $hints = [
            '/nood/' => 'off',
            '/email/' => 'email',
            '/tussenvoegsel/' => 'additional-name',
            '/voornaam/' => 'given-name',
            '/achternaam/' => 'family-name',
            '/telefoon|phone|mobiel/' => 'tel',
            '/postcode/' => 'postal-code',
            '/plaats/' => 'address-level2',
            '/straat|adres/' => 'street-address',
        ];

        foreach ($hints as $pattern => $hint) {
            if (preg_match($pattern, $key) === 1) {
                return [ $type, $hint ];
            }
        }

        return [ $type, '' ];
    }

    /**
     * Renders a single component if it is currently visible.
     *
     * @param array                $field  Field configuration.
     * @param array                $data   Current wizard data.
     * @param array<string,string> $errors Validation errors.
     * @param string               $namePrefix Field name prefix.
     * @param array<string, mixed> $data
     * @param array<string, mixed> $field
     */
    private function renderComponent(array $field, array $data, array $errors, string $namePrefix = 'cjw_field_'): void
    {
        $type = (string) ($field['type'] ?? 'text');
        $key = (string) ($field['key'] ?? '');
        $value = $key !== '' ? ($data[ $key ] ?? null) : null;
        $error = $key !== '' ? ($errors[ $key ] ?? null) : null;
        $isVisible = CJW_Wizard_Conditions::isVisible($field, $data);
        $conditionAttributes = $this->buildConditionAttributes($field);

        $this->renderField($field, $value, $error, $namePrefix, $data, $errors);
    }

    /**
     * Renders a single input field.
     *
     * @param array       $field      Field configuration.
     * @param mixed       $value      Current value.
     * @param string|null $error      Validation error.
     * @param string      $namePrefix Field name prefix.
     * @param array       $data       Current wizard data.
     * @param array       $errors     Validation errors.
     * @param array<string, mixed> $data
     * @param array<string, string> $errors
     * @param array<string, mixed> $field
     */
    private function renderField(array $field, mixed $value, ?string $error, string $namePrefix, array $data, array $errors = []): void
    {
        $key = (string) ($field['key'] ?? '');
        $label = (string) ($field['label'] ?? $key);
        $type = (string) ($field['type'] ?? 'text');
        $required = ! empty($field['required']);
        $inputName = $this->buildInputName($namePrefix, $key);
        $inputId = $this->buildInputId($inputName);
        $isVisible = CJW_Wizard_Conditions::isVisible($field, $data);
        $conditionAttributes = $this->buildConditionAttributes($field);

        // Here rather than in renderComponent(), so that repeater rows get these too.
        if ($type === 'repeater') {
            $this->renderRepeater($field, $value, $data, $errors, $namePrefix);
            return;
        }

        if ($type === 'heading') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buildConditionAttributes() escapes every attribute value.
            echo '<div class="cjw-field cjw-field-heading" ' . ($isVisible ? '' : 'style="display:none;"') . ' ' . $conditionAttributes . '>';
            echo '<h3>' . esc_html((string) ($field['label'] ?? '')) . '</h3>';
            echo '</div>';
            return;
        }

        if ($type === 'html') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buildConditionAttributes() escapes every attribute value.
            echo '<div class="cjw-field cjw-field-html" ' . ($isVisible ? '' : 'style="display:none;"') . ' ' . $conditionAttributes . '>';
            echo '<div class="cjw-html-content">' . wp_kses_post((string) ($field['label'] ?? '')) . '</div>';
            echo '</div>';
            return;
        }

        $classes = [ 'cjw-field', 'cjw-field-' . $type ];
        if ($error) {
            $classes[] = 'cjw-has-error';
        }

        $isGroup = $type === 'radio' || $type === 'checkbox_group';
        $tag = $isGroup ? 'fieldset' : 'div';
        $errorId = $inputId . '_error';
        $hasError = $error !== null && $error !== '';
        // Both parts are built from escaped values.
        $describedBy = $hasError ? ' aria-describedby="' . esc_attr($errorId) . '"' : '';
        $invalid = $hasError ? ' aria-invalid="true"' . $describedBy : '';

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buildConditionAttributes() escapes every attribute value.
        echo '<' . $tag . ($isGroup ? ' id="' . esc_attr($inputId) . '" tabindex="-1"' . $describedBy : '') . ' class="' . esc_attr(implode(' ', $classes)) . '" ' . ($isVisible ? '' : 'style="display:none;"') . ' ' . $conditionAttributes . '>';

        if ($isGroup) {
            echo '<legend>'
                . esc_html($label)
                . ($required ? '<span class="cjw-field-required-mark">*</span>' : '')
                . '</legend>';
        } elseif ($type !== 'checkbox') {
            echo '<label for="' . esc_attr($inputId) . '">'
                . esc_html($label)
                . ($required ? '<span class="cjw-field-required-mark">*</span>' : '')
                . '</label>';
        }

        if ($hasError) {
            echo '<span class="cjw-error" id="' . esc_attr($errorId) . '">' . esc_html($error) . '</span>';
        }

        $requiredAttr = $required ? 'required' : '';
        $fieldValue = is_array($value) ? '' : (string) $value;
        $maxLength = CJW_Wizard_Engine::maxLength($field);

        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $invalid and $describedBy are built from escaped values above.
        switch ($type) {
            case 'radio':
                echo '<div class="cjw-radio-group">';
                $selectedValue = $this->resolveRadioValue($field, $value);
                foreach (($field['options'] ?? []) as $index => $option) {
                    $normalizedOption = $this->normalizeRadioOption($option);
                    $optionValue = $normalizedOption['value'];
                    $optionLabel = $normalizedOption['label'];
                    $optionId = $this->buildInputId($inputName . '_' . (string) $index);
                    echo '<div class="cjw-radio-option">';
                    echo '<label for="' . esc_attr($optionId) . '">';
                    echo '<input type="radio" id="' . esc_attr($optionId) . '" name="' . esc_attr($inputName) . '" value="' . esc_attr($optionValue) . '" ' . checked($selectedValue, $optionValue, false) . ' ' . esc_attr($requiredAttr) . '>';
                    echo ' <span>' . esc_html($optionLabel) . '</span></label>';

                    if ($normalizedOption['fields'] !== []) {
                        $isOptionSelected = $selectedValue === $optionValue;
                        echo '<div class="cjw-radio-option-children indented-checkboxes" '
                            . ($isOptionSelected ? '' : 'style="display:none;"')
                            . ' data-condition-field="' . esc_attr($key) . '"'
                            . ' data-condition-operator="equals"'
                            . ' data-condition-value="' . esc_attr($optionValue) . '">';

                        foreach ($normalizedOption['fields'] as $childField) {
                            $this->renderComponent($childField, $data, $errors, $namePrefix);
                        }

                        echo '</div>';
                    }

                    echo '</div>';
                }
                echo '</div>';
                break;

            case 'textarea':
                echo '<textarea name="' . esc_attr($inputName) . '" id="' . esc_attr($inputId) . '" rows="4" maxlength="' . absint($maxLength) . '" ' . esc_attr($requiredAttr) . $invalid . '>'
                    . esc_textarea(is_array($value) ? '' : (string) $value)
                    . '</textarea>';
                break;

            case 'checkbox':
                echo '<label>';
                echo '<input type="checkbox" name="' . esc_attr($inputName) . '" id="' . esc_attr($inputId) . '" value="1" ' . checked($value, '1', false) . ' ' . esc_attr($requiredAttr) . $invalid . '>';
                echo ' ' . esc_html($label) . ($required ? ' *' : '') . '</label>';
                break;

            case 'checkbox_group':
                $selectedValues = is_array($value) ? array_map('strval', $value) : [];
                echo '<div class="cjw-checkbox-group indented-checkboxes">';
                foreach (($field['options'] ?? []) as $index => $option) {
                    $normalizedOption = $this->normalizeCheckboxOption($option);
                    $optionValue = $normalizedOption['value'];
                    $optionLabel = $normalizedOption['label'];
                    $optionId = $this->buildInputId($inputName . '_' . (string) $index);

                    echo '<label for="' . esc_attr($optionId) . '">';
                    echo '<input type="checkbox" id="' . esc_attr($optionId) . '" name="' . esc_attr($inputName) . '[]" value="' . esc_attr($optionValue) . '" ' . checked(in_array($optionValue, $selectedValues, true), true, false) . '>';
                    echo ' <span>' . esc_html($optionLabel) . '</span></label>';
                }
                echo '</div>';
                break;

            default:
                [ $inputType, $autocomplete ] = $this->inputHints(
                    $key,
                    $type === 'email' || $type === 'date' ? $type : 'text',
                    str_contains($namePrefix, '[')
                );
                echo '<input type="' . esc_attr($inputType) . '" name="' . esc_attr($inputName) . '" id="' . esc_attr($inputId) . '" value="' . esc_attr($fieldValue) . '" ' . esc_attr($requiredAttr)
                    . ($inputType !== 'date' ? ' maxlength="' . absint($maxLength) . '"' : '')
                    . ($autocomplete !== '' ? ' autocomplete="' . esc_attr($autocomplete) . '"' : '') . $invalid . '>';
                break;
        }

        // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

        echo '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'fieldset' or 'div'.
    }

    /**
     * Renders a repeater field with nested sub-fields.
     *
     * @param array                $field  Repeater configuration.
     * @param mixed                $values Current repeater values.
     * @param array                $data   Current wizard data.
     * @param array<string,string> $errors Validation errors.
     * @param array<string, mixed> $data
     * @param array<string, mixed> $field
     */
    private function renderRepeater(array $field, mixed $values, array $data, array $errors, string $namePrefix): void
    {
        $key = (string) ($field['key'] ?? '');
        $rows = is_array($values) && $values !== [] ? $values : [ [] ];
        $maxEntries = (int) ($field['max_entries'] ?? 0);
        $isVisible = CJW_Wizard_Conditions::isVisible($field, $data);
        $conditionAttributes = $this->buildConditionAttributes($field);
        $name = $this->buildInputName($namePrefix, $key);
        // "cjw_field_kinderen[0][groep_met]" is "kinderen.0.groep_met" to the validator.
        $path = trim(str_replace([ '][', '[' ], '.', substr($name, strlen('cjw_field_'))), ']');
        $containerId = 'repeater-' . str_replace('.', '_', $path);
        $groupError = $errors[ $path ] ?? null;

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buildConditionAttributes() escapes every attribute value.
        echo '<div class="cjw-repeater-container" id="' . esc_attr($containerId) . '" data-name="' . esc_attr($name) . '" tabindex="-1" data-max-entries="' . esc_attr((string) $maxEntries) . '" ' . ($isVisible ? '' : 'style="display:none;"') . ' ' . $conditionAttributes . '>';
        echo '<h4>' . esc_html((string) ($field['label'] ?? $key)) . '</h4>';

        if ($groupError !== null && $groupError !== '') {
            echo '<span class="cjw-error">' . esc_html($groupError) . '</span>';
        }

        echo '<div class="cjw-repeater-items">';

        foreach ($rows as $index => $rowValues) {
            $rowValues = is_array($rowValues) ? $rowValues : [];
            echo '<div class="cjw-repeater-row">';
            echo '<button type="button" class="cjw-remove-repeater-row" aria-label="' . esc_attr__('Verwijderen', 'cjw') . '">&times;</button>';

            foreach (($field['fields'] ?? []) as $subField) {
                $subKey = (string) ($subField['key'] ?? '');
                $rowDataContext = [ ...$data, ...$rowValues ];
                $this->renderField(
                    $subField,
                    $rowValues[ $subKey ] ?? null,
                    $errors[ "{$path}.{$index}.{$subKey}" ] ?? null,
                    "{$name}[{$index}][",
                    $rowDataContext,
                    $errors
                );
            }

            echo '</div>';
        }

        echo '</div>';
        // A group inside a row names what it adds, so it is not mistaken for the outer button.
        $addLabel = str_contains($namePrefix, '[')
            /* translators: %s: what one row holds, such as "naam". */
            ? sprintf(__('Nog een %s toevoegen', 'cjw'), strtolower((string) ($field['fields'][0]['label'] ?? '')))
            : __('Voeg nog een toe', 'cjw');
        echo '<button type="button" class="button cjw-add-repeater-row">' . esc_html($addLabel) . '</button>';
        echo '</div>';
    }

    /**
     * Flattens the entire form config into a lookup of key => label.
     *
     * @param array<int, mixed> $steps
     *
     * @return array<string, mixed>
     */
    private function flattenFieldLabels(array $steps): array
    {
        $map = [];
        foreach ($steps as $step) {
            foreach (($step['fields'] ?? []) as $field) {
                $this->mapFieldLabel($field, $map);
            }
        }
        return $map;
    }

    /**
     * Records one field's label, and those of anything nested inside it.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $map
     */
    private function mapFieldLabel(array $field, array &$map): void
    {
        $key = (string) ($field['key'] ?? '');
        $label = (string) ($field['label'] ?? '');

        if ($key !== '' && $label !== '') {
            $map[ $key ] = $label;
        }

        if (isset($field['fields']) && is_array($field['fields'])) {
            foreach ($field['fields'] as $subField) {
                $this->mapFieldLabel($subField, $map);
            }
        }

        if (isset($field['options']) && is_array($field['options'])) {
            foreach ($field['options'] as $option) {
                if (! is_array($option) || ! isset($option['fields']) || ! is_array($option['fields'])) {
                    continue;
                }

                foreach ($option['fields'] as $subField) {
                    $this->mapFieldLabel($subField, $map);
                }
            }
        }
    }

    /**
     * The stored value for a radio field, whichever option shape the form uses.
     *
     * @param array<string, mixed> $field
     */
    private function resolveRadioValue(array $field, mixed $value): string
    {
        $currentValue = is_array($value) ? '' : (string) ($value ?? '');

        if ($currentValue !== '') {
            return $currentValue;
        }

        foreach (($field['options'] ?? []) as $option) {
            $normalizedOption = $this->normalizeRadioOption($option);

            if (! empty($normalizedOption['default'])) {
                return $normalizedOption['value'];
            }
        }

        return '';
    }

    /**
     * Normalizes one radio option to a value and a label.
     *
     * @return array<string, mixed>
     */
    private function normalizeRadioOption(mixed $option): array
    {
        if (is_array($option)) {
            $label = (string) ($option['label'] ?? ($option['value'] ?? ''));
            $value = (string) ($option['value'] ?? $label);
            $fields = is_array($option['fields'] ?? null) ? $option['fields'] : [];

            return [
                'label' => $label,
                'value' => $value,
                'default' => ! empty($option['default']),
                'fields' => $fields,
            ];
        }

        $value = (string) $option;

        return [
            'label' => $value,
            'value' => $value,
            'default' => false,
            'fields' => [],
        ];
    }

    /**
     * Normalizes one checkbox option to a value and a label.
     *
     * @return array<string, mixed>
     */
    private function normalizeCheckboxOption(mixed $option): array
    {
        if (is_array($option)) {
            $label = (string) ($option['label'] ?? ($option['value'] ?? ''));
            $value = (string) ($option['value'] ?? $label);

            return [
                'label' => $label,
                'value' => $value,
            ];
        }

        $value = (string) $option;

        return [
            'label' => $value,
            'value' => $value,
        ];
    }

    private function humanizeKey(string $key): string
    {
        return ucfirst(str_replace('_', ' ', $key));
    }

    /**
     * Builds the form action URL.
     */
    private function getFormActionUrl(string $token): string
    {
        // The token is carried by the hidden field and the session cookie, never
        // by the URL: a link to a half-filled registration must not resume it.
        unset($token);

        return remove_query_arg([ 'token', 'reset_wizard', '_cjw_reset_nonce' ]) . '#cjw-wizard';
    }

    /**
     * Builds a reset URL protected by a nonce.
     */
    private function getResetUrl(string $token): string
    {
        $url = add_query_arg('reset_wizard', '1', remove_query_arg([ 'token', '_cjw_reset_nonce' ]));

        return wp_nonce_url($url, 'cjw_wizard_reset_' . $token, '_cjw_reset_nonce');
    }

    /**
     * Builds an input name from the current prefix.
     */
    private function buildInputName(string $namePrefix, string $key): string
    {
        $inputName = "{$namePrefix}{$key}";

        if (str_contains($namePrefix, '[')) {
            $inputName .= ']';
        }

        return $inputName;
    }

    /**
     * Builds a DOM-safe input ID.
     */
    private function buildInputId(string $inputName): string
    {
        return sanitize_html_class(str_replace([ '][', '[', ']' ], [ '_', '_', '' ], $inputName));
    }

    /**
     * Serializes a field condition into data attributes for front-end toggling.
     *
     * @param array<string, mixed> $node
     */
    private function buildConditionAttributes(array $node): string
    {
        $condition = $node['condition'] ?? null;

        if (! is_array($condition) || empty($condition['field']) || empty($condition['operator'])) {
            return '';
        }

        return sprintf(
            'data-condition-field="%s" data-condition-operator="%s" data-condition-value="%s"',
            esc_attr((string) $condition['field']),
            esc_attr((string) $condition['operator']),
            esc_attr((string) ($condition['value'] ?? ''))
        );
    }

    /**
     * This form's settings, over the defaults.
     *
     * @return array<string, mixed>
     */
    private function getSettings(): array
    {
        return cjw_localize_value(wp_parse_args(
            $this->config['settings'] ?? [],
            CJW_Wizard_Defaults::settings()
        ));
    }
}
