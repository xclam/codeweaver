<?php

namespace WildFoundry\CodeWeaver\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use WildFoundry\CodeWeaver\Services\CompanyContext;

class CompanySwitchController extends Controller
{
    public function __construct(private CompanyContext $context)
    {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
        ]);

        // Server-side membership verification — a browser value alone
        // never establishes the context (CDC V1.7 §2.2).
        if (! $this->context->switchTo($request->user(), (int) $validated['company_id'])) {
            abort(403, 'You do not belong to this company.');
        }

        return redirect()->route('codeweaver.studio.dashboard');
    }
}
