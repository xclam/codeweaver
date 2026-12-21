<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings;

use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;
use WildFoundry\CodeWeaver\Models\Company;

/**
 * CompanyManagement — Studio administration of companies and their user
 * memberships (CCT §2.1/§3.3). Attachments and defaults are always written
 * server-side from this permission-gated screen; a browser-supplied company
 * id never establishes context by itself (§2.2).
 */
class CompanyManagement extends Component
{
    public ?int  $editingId = null;
    public string $name     = '';
    public string $code     = '';
    public bool   $isDefault = false;

    public ?int  $selectedId  = null;
    public string $attachEmail = '';

    public ?string $notice = null;
    public ?string $error  = null;

    protected function rules(): array
    {
        $codeUnique = 'unique:companies,code';

        if ($this->editingId !== null) {
            $codeUnique .= ',' . $this->editingId;
        }

        return [
            'name'      => ['required', 'string', 'max:120'],
            'code'      => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/', $codeUnique],
            'isDefault' => ['boolean'],
        ];
    }

    #[Computed]
    public function companies()
    {
        return Company::query()
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (Company $company) {
                $company->members_count = DB::table('company_user')
                    ->where('company_id', $company->id)
                    ->count();

                return $company;
            });
    }

    #[Computed]
    public function members()
    {
        if ($this->selectedId === null) {
            return collect();
        }

        return Company::with('users')->find($this->selectedId)?->users ?? collect();
    }

    public function createCompany(): void
    {
        $this->authorizeManage();

        $validated = $this->validate();

        DB::transaction(function () use ($validated) {
            if ($validated['isDefault']) {
                Company::query()->update(['is_default' => false]);
            }

            Company::create([
                'name'      => $validated['name'],
                'code'      => strtoupper($validated['code']),
                'is_default' => $validated['isDefault'],
            ]);
        });

        $this->resetForm();
        $this->notice = 'Company created.';
    }

    public function editCompany(int $id): void
    {
        $this->authorizeManage();

        $company = Company::find($id);

        if (! $company) {
            return;
        }

        $this->editingId = $company->id;
        $this->name      = $company->name;
        $this->code      = $company->code;
        $this->isDefault = (bool) $company->is_default;
    }

    public function updateCompany(): void
    {
        $this->authorizeManage();

        if ($this->editingId === null) {
            return;
        }

        $validated = $this->validate();

        DB::transaction(function () use ($validated) {
            if ($validated['isDefault']) {
                Company::query()->whereKeyNot($this->editingId)->update(['is_default' => false]);
            }

            Company::whereKey($this->editingId)->update([
                'name'      => $validated['name'],
                'code'      => strtoupper($validated['code']),
                'is_default' => $validated['isDefault'],
            ]);
        });

        $this->resetForm();
        $this->notice = 'Company updated.';
    }

    public function setDefault(int $id): void
    {
        $this->authorizeManage();

        DB::transaction(function () use ($id) {
            Company::query()->update(['is_default' => false]);
            Company::whereKey($id)->update(['is_default' => true]);
        });

        $this->notice = 'Default company updated.';
    }

    public function selectCompany(int $id): void
    {
        $this->selectedId  = $this->selectedId === $id ? null : $id;
        $this->attachEmail = '';
        $this->error       = null;
    }

    public function attachUser(): void
    {
        $this->authorizeManage();

        if ($this->selectedId === null) {
            return;
        }

        $this->validate(['attachEmail' => ['required', 'email']]);

        $model = config('auth.providers.users.model', \App\Models\User::class);
        $user  = $model::where('email', strtolower($this->attachEmail))->first();

        if (! $user) {
            $this->error = 'No user with this e-mail address.';
            return;
        }

        DB::table('company_user')->updateOrInsert(
            ['company_id' => $this->selectedId, 'user_id' => $user->getAuthIdentifier()],
            ['created_at' => now(), 'updated_at' => now()]
        );

        $this->attachEmail = '';
        $this->notice      = 'User attached to the company.';
    }

    public function detachUser(int $userId): void
    {
        $this->authorizeManage();

        if ($this->selectedId === null) {
            return;
        }

        DB::table('company_user')
            ->where('company_id', $this->selectedId)
            ->where('user_id', $userId)
            ->delete();

        $this->notice = 'User detached from the company.';
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->name      = '';
        $this->code      = '';
        $this->isDefault = false;
        $this->resetValidation();
    }

    public function render()
    {
        $this->authorizeManage();

        return view('codeweaver::livewire.studio.settings.company-management')
            ->layout('codeweaver::layouts.studio');
    }

    private function authorizeManage(): void
    {
        if (! auth()->user()?->can('studio.companies.manage')) {
            abort(403);
        }
    }
}
