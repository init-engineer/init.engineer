<footer class="c-footer">
    <div>
        <strong>
            @lang('Copyright') &copy; {{ date('Y') }}
            <x-utils.link href="http://laravel-boilerplate.com" target="_blank" :text="__(appName())" />
        </strong>

        @lang('All Rights Reserved')
        @inject('revision', 'App\Helpers\GitRevision')
        <span class="text-nowrap" dir="ltr">
            <span class="d-none d-sm-inline">·</span>
            @if ($sha = $revision->current())
                Git <span class="text-monospace user-select-all" title="{{ $sha }}">{{ substr($sha, 0, 12) }}</span>
            @else
                @lang('Unknown version')
            @endif
        </span>
    </div>

    <div class="mfs-auto">
        @lang('Powered by')
        <x-utils.link href="http://laravel-boilerplate.com" target="_blank" :text="__(appName())" /> &
        <x-utils.link href="https://coreui.io" target="_blank" text="CoreUI" />
    </div>
</footer>
