<div class="ss-field">
    <label for="{{ $name }}">{{ $label }}</label>
    <div class="ss-input">
        <i class="{{ $icon }}"></i>
        <input id="{{ $name }}" type="text" class="form-control" name="{{ $name }}" value="{{ $value }}">
    </div>
    @if(!empty($hint))
        <div class="small text-muted mt-1">{{ $hint }}</div>
    @endif
</div>
