<?php

namespace Modules\Workspace\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\DocumentTemplate;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Documents\Services\DocumentTemplateService;
use InvalidArgumentException;

class UpdateOnboardingStepAction
{
    public function __construct(
        private readonly DocumentTemplateService $templates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        User $actor,
        string $step,
        array $validated,
        int $wizardStepInput,
        ?string $ip,
    ): Business {
        $state = is_array($business->onboarding_state) ? $business->onboarding_state : [];
        $nextWizardStep = $business->onboarding_step ?: 1;

        switch ($step) {
            case 'business_info':
                $business->update($validated);
                $state['business_info_done'] = true;
                $nextWizardStep = max($nextWizardStep, 3);
                break;

            case 'skip_logo':
                $state['logo_skipped'] = true;
                $nextWizardStep = max($nextWizardStep, 4);
                break;

            case 'branding':
                $business->update($validated);
                $nextWizardStep = max($nextWizardStep, 4);
                break;

            case 'currency_tax':
                $business->update($validated);
                $state['currency_tax_done'] = true;
                $nextWizardStep = max($nextWizardStep, 5);
                break;

            case 'banking':
                $business->update($validated);
                $state['banking_done'] = true;
                $nextWizardStep = max($nextWizardStep, 6);
                break;

            case 'templates':
                $invTpl = DocumentTemplate::where('business_id', $business->id)
                    ->where('type', 'invoice')
                    ->findOrFail($validated['invoice_template_id']);
                $recTpl = DocumentTemplate::where('business_id', $business->id)
                    ->where('type', 'receipt')
                    ->findOrFail($validated['receipt_template_id']);

                $this->templates->setDefault($invTpl);
                $this->templates->setDefault($recTpl);

                if (! empty($validated['brand_color'])) {
                    $business->update([
                        'brand_color' => $validated['brand_color'],
                        'accent_color' => $validated['accent_color'] ?? $business->accent_color,
                    ]);
                    $invTpl->update(['primary_color' => $validated['brand_color']]);
                    $recTpl->update(['primary_color' => $validated['brand_color']]);
                }

                $state['templates_done'] = true;
                $nextWizardStep = max($nextWizardStep, 7);
                break;

            case 'skip_team':
                $state['team_skipped'] = true;
                $nextWizardStep = max($nextWizardStep, 8);
                break;

            case 'advance':
                $nextWizardStep = max(1, min(9, $wizardStepInput));
                break;

            default:
                throw new InvalidArgumentException('Unknown onboarding step.');
        }

        $business->forceFill([
            'onboarding_step' => $nextWizardStep,
            'onboarding_state' => $state,
        ])->save();

        $fresh = $business->fresh();

        $this->audit->log($fresh, $actor, 'onboarding.step_saved', $fresh, [
            'step' => $step,
            'onboarding_step' => $nextWizardStep,
        ], $ip);

        return $fresh;
    }
}
