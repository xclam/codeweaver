<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Development;

use Livewire\Component;
use WildFoundry\CodeWeaver\Concerns\AuthorizesStudioAccess;
use WildFoundry\CodeWeaver\Models\BuilderView;

/**
 * ViewList — screens created with the drag & drop builder.
 */
class ViewList extends Component
{
    use AuthorizesStudioAccess;

    public function deleteView(int $id): void
    {
        $this->authorizeStudioPermission('studio.views.manage');

        $view = BuilderView::find($id);

        if ($view) {
            $view->delete();
            session()->flash('message', "Screen '{$view->name}' deleted.");
        }
    }

    public function render()
    {
        $this->authorizeStudioPermission('studio.views.manage');

        $views = BuilderView::orderBy('name')->paginate(15);

        return view('codeweaver::livewire.studio.development.view-list', [
            'views' => $views,
        ])->layout('codeweaver::layouts.studio');
    }
}
