{{--
    The title, description and author of a widget listing, on the add and edit
    forms. Nothing is put round them, so the form's own gap spaces them.
--}}
@use('App\Support\Ui')
@props(['values', 'max'])
<label class="flex flex-col gap-1.5 text-sm">
    <span class="text-neutral-400">Title</span>
    <input name="title" required maxlength="{{ $max['title'] }}" value="{{ $values['title'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
</label>
<label class="flex flex-col gap-1.5 text-sm">
    <span class="text-neutral-400">Description, optional</span>
    <textarea name="description" rows="4" maxlength="{{ $max['description'] }}" class="{{ Ui::FIELD }}">{{ $values['description'] }}</textarea>
</label>
<label class="flex flex-col gap-1.5 text-sm">
    <span class="text-neutral-400">Author</span>
    <input name="author" required maxlength="{{ $max['author'] }}" value="{{ $values['author'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
</label>
