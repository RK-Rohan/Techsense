<form action="{{ route('terms-conditions.destroy', $id) }}" method="POST" class="terms-delete-form" style="display: inline">
    @csrf
    @method('DELETE')
    <button type="submit" class="btn btn-xs btn-danger">@lang('messages.delete')</button>
</form>
