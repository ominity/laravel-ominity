<?php

namespace Ominity\Laravel\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Ominity\Api\Types\Modules\Forms\FieldType;

class FormValidationService
{
    /**
     * Validate the incoming request using form-defined rules.
     *
     * @param  object  $form  A form with its `fields` (see OminityFormService::get()).
     */
    public function validate(Request $request, object $form): array
    {
        $validation = $this->build($form);

        $validator = Validator::make(
            $request->all(),
            $validation['rules'],
            $validation['messages'],
            $validation['attributes']
        );

        $validator->validate();

        return $validator->validated();
    }

    /**
     * Build the validation rules, messages, and attributes for a form.
     *
     * @param  object  $form  A form with its `fields`.
     */
    public function build(object $form): array
    {
        $rules = [];
        $messages = [];
        $attributes = [];

        foreach ($form->fields ?? [] as $field) {
            $fieldKey = $field->name;
            $validation = $field->validation ?? new \stdClass;

            $attributes[$fieldKey] = ($field->label ?? null) ?: '';

            if ($field->type == FieldType::HONEYPOT) {
                $rules[$fieldKey] = ['nullable', 'string', 'size:0'];

                continue;
            }

            $fieldRules = [];

            if ($validation->isRequired ?? false) {
                $fieldRules[] = 'required';
            }

            if ($field->type == FieldType::EMAIL) {
                $fieldRules[] = 'email';
            }

            if ($field->type == FieldType::NUMBER) {
                $fieldRules[] = 'numeric';
            }

            if ($field->type == FieldType::MULTICHECKBOX) {
                $fieldRules[] = 'array';
            }

            if ($field->type == FieldType::FILE) {
                $fieldRules[] = 'file';
            }

            if (isset($validation->minLength)) {
                $fieldRules[] = 'min:'.$validation->minLength;
            }

            if (isset($validation->maxLength)) {
                $fieldRules[] = 'max:'.$validation->maxLength;
            }

            if (! empty($validation->rules)) {
                $fieldRules = array_merge($fieldRules, (array) $validation->rules);
            }

            if ($fieldRules) {
                $rules[$fieldKey] = $fieldRules;

                if (! empty($validation->message)) {
                    $messages[$fieldKey] = $validation->message;
                }
            }
        }

        return [
            'rules' => $rules,
            'messages' => $messages,
            'attributes' => $attributes,
        ];
    }
}
