<?php

namespace Ominity\Laravel\Views\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class FormField extends Component
{
    public object $field;

    /**
     * Create a new component instance.
     *
     * @param  object  $field  A form field as an object (see OminityFormService).
     */
    public function __construct(object $field)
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

        $componentClass = 'Ominity\\Laravel\\Views\\Components\\FormField\\'.ucfirst($field->type);

        if (class_exists($componentClass)) {
            $component = app($componentClass, ['field' => $field]);

            return $component->render();
        }

        return '';
    }
}
