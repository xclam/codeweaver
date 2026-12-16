<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Development;

use Livewire\Component;
use WildFoundry\CodeWeaver\Models\BuilderView;

/**
 * ViewList — screens created with the drag & drop builder.
 */
class ViewList extends Component
{
    public function deleteView(int $id): void
    {
        $view = BuilderView::find($id);

        if ($view) {
            $view->delete();
            session()->flash('message', "Screen '{$view->name}' deleted.");
        }
    }

    public function render()
    {
        $views = BuilderView::orderBy('name')->paginate(15);

        return view('codeweaver::livewire.studio.development.view-list', [
            'views' => $views,
        ])->layout('codeweaver::layouts.studio');
    }
}
