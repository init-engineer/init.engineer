<x-utils.view-button :href="route('frontend.companie.show', $companie->uuid)" />

@unless($companie->blockade)
    <x-utils.edit-button :href="route('frontend.companie.edit', $companie->uuid)" />
@endunless
<a class="btn btn-info btn-sm" href="{{ route('frontend.companie.jobs.index', $companie->uuid) }}">管理職缺</a>

<x-utils.delete-button :href="route('frontend.companie.destroy', $companie->uuid)" />
