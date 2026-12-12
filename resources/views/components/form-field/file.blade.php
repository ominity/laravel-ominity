<div class="form-field-file form-group {{ ($field->isInline ?? false) ? 'form-inline' : '' }} {{ $field->css->classes ?? '' }}" style="{{ $style }}">
    <label for="{{ $id }}" class="{{ ($field->isLabelVisible ?? true) ? 'form-label' : 'sr-only' }}">{{ $field->label }}
        @if ($field->validation->isRequired ?? false)
            <span class="form-required-marker">*</span>
        @endif
    </label>
    <div class="input-group">
        <input name="{{ $field->name }}" type="file" class="form-control" id="{{ $id }}" @if ($field->validation->isRequired ?? false) required="" @endif>
        @if ($field->helper ?? null)
            <small class="form-text text-muted">{{ $field->helper }}</small>
        @endif
        @if ($field->validation->message ?? null)
            <div class="invalid-feedback">{{ $field->validation->message }}</div>
        @endif
    </div>
</div>
