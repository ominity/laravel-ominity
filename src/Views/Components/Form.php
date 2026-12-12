<?php

namespace Ominity\Laravel\Views\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Services\OminityFormService;
use Ominity\Laravel\Views\Components\FormField\File;

class Form extends Component
{
    /**
     * The form as an object with its `fields`.
     */
    public object $form;

    public array $rows = [];

    /**
     * Create a new component instance.
     *
     * @param  int|string|object  $form  A form id, or a form read with `include=fields`.
     */
    public function __construct(
        int|string|object $form,
        public string $class = '',
        public bool $ajax = false
    ) {
        $forms = app(OminityFormService::class);

        $this->form = is_int($form) || is_string($form)
            ? $forms->get($form)
            : (isset($form->fields) && is_array($form->fields) && ! $form instanceof Resource ? $form : $forms->toObject($form));

        $this->rows = $this->buildFieldRows();
    }

    /**
     * Get the view / contents that represent the component.
     *
     * @return View|string
     */
    public function render()
    {
        return view('ominity::components.form', [
            'form' => $this->form,
            'rows' => $this->rows,
            'class' => $this->class,
            'ajax' => $this->ajax,
            'hasFiles' => $this->hasFileFields(),
        ])->render();
    }

    protected function hasFileFields(): bool
    {
        foreach ($this->form->fields as $field) {
            if (($field->type ?? null) === File::TYPE) {
                return true;
            }
        }

        return false;
    }

    protected function buildFieldRows(): array
    {
        $rows = [];
        $currentRow = [];

        foreach ($this->form->fields as $field) {
            if (in_array($field->type, ['hidden', 'metadata', 'honeypot'])) {
                continue;
            }

            if (! ($field->isInline ?? false)) {
                if (! empty($currentRow)) {
                    $rows[] = $currentRow;
                    $currentRow = [];
                }
                $rows[] = [$field];
            } else {
                $currentRow[] = $field;
            }
        }

        if (! empty($currentRow)) {
            $rows[] = $currentRow;
        }

        return $rows;
    }
}
