<?php

namespace App\Services\Hiring;

use App\Models\Applicant;

/**
 * STUB from the foundation (no-op). The automations agent (B3) replaces the
 * body: match the stage's active automations for $trigger, evaluate
 * conditions, run the actions (or queue a delayed run), loop guard max depth
 * 10. The signature is final.
 *
 * Instance method: resolve with app(AutomationEngine::class) so it can be
 * mocked in tests.
 */
class AutomationEngine
{
    public function fire(Applicant $applicant, string $trigger, array $context = []): void
    {
        // Implemented by the automations agent.
    }
}
