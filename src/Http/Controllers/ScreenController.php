<?php

namespace WildFoundry\CodeWeaver\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\View\View;
use WildFoundry\CodeWeaver\Models\BuilderView;

/**
 * Renders compiled drag & drop screens.
 *
 * GET  /s/{slug}          → renders the compiled Blade view; when the screen
 *                           is bound to an entity, ?record={id} loads one row.
 * POST /s/{slug}/submit   → persists the bound fields through the entity's
 *                           generated Eloquent model.
 */
class ScreenController extends Controller
{
    public function render(string $slug, Request $request): View
    {
        $view = BuilderView::where('slug', $slug)->where('status', BuilderView::STATUS_COMPILED)->firstOrFail();

        $record = null;
        $entity = $view->boundEntity();

        if ($entity && $request->filled('record')) {
            $modelClass = $this->modelClassFor($entity->name);

            if ($modelClass && class_exists($modelClass)) {
                $record = $modelClass::query()->findOrFail($request->integer('record'));
            }
        }

        return view('builder-generated.screens.' . $view->slug, [
            'record'     => $record,
            'screenName' => $view->name,
        ]);
    }

    public function store(string $slug, Request $request): RedirectResponse
    {
        $view = BuilderView::where('slug', $slug)->where('status', BuilderView::STATUS_COMPILED)->firstOrFail();

        $entity = $view->boundEntity();

        if (! $entity) {
            return back()->with('error', 'This screen is not bound to an entity.');
        }

        $modelClass = $this->modelClassFor($entity->name);

        if (! $modelClass || ! class_exists($modelClass)) {
            return back()->with('error', "Generated model for entity '{$entity->name}' not found. Compile the entity first.");
        }

        $boundFields = collect($view->layoutElements())
            ->pluck('config.bindField')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $data = $request->only($boundFields);

        foreach ($data as $key => $value) {
            if (is_string($value) && trim($value) === '') {
                $data[$key] = null;
            }
        }

        $recordId = $request->input('record');

        if ($recordId) {
            $modelClass::query()->findOrFail($recordId)->update($data);
        } else {
            $modelClass::query()->create($data);
        }

        return redirect()
            ->route('screen.' . $slug, $recordId ? ['record' => $recordId] : [])
            ->with('success', 'Saved.');
    }

    private function modelClassFor(string $entityName): ?string
    {
        if (! preg_match('/^[A-Z][a-zA-Z0-9]+$/', $entityName)) {
            return null;
        }

        $studly = Str::studly($entityName);

        $child = 'App\\Models\\' . $studly;
        if (class_exists($child)) {
            return $child;
        }

        $base = 'App\\CodeWeaver\\Generated\\Models\\' . $studly;

        return class_exists($base) ? $base : null;
    }
}
