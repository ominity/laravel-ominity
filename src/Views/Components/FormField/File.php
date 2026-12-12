<?php

namespace Ominity\Laravel\Views\Components\FormField;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\View\Component;

class File extends Component
{
    /**
     * The form field type this component renders.
     */
    public const TYPE = 'file';

    public $field;

    /**
     * Create a new component instance.
     *
     * @param  array  $items
     * @return void
     */
    public function __construct($field)
    {
        $this->field = $field;
    }

    /**
     * Get the view / contents that represent the component.
     *
     * @return View|string
     */
    public function render()
    {
        $field = $this->field;

        $id = $field->css->id ?? Str::random(10);

        $style = $field->width ? "min-width: {$field->width};" : '';

        return view('ominity::components.form-field.file', compact('field', 'id', 'style'));
    }
}
