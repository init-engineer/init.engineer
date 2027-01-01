<nav class="nav nav-pills mb-3" aria-label="廣告複核">
    <a class="nav-link {{ request()->routeIs('admin.social.moderation.index') && !request()->boolean('history') ? 'active' : '' }}"
        href="{{ route('admin.social.moderation.index') }}">待處理</a>
    <a class="nav-link {{ request()->boolean('history') ? 'active' : '' }}"
        href="{{ route('admin.social.moderation.index', ['history' => 1]) }}">全部案件</a>
    <a class="nav-link {{ request()->routeIs('admin.social.moderation.sources') ? 'active' : '' }}"
        href="{{ route('admin.social.moderation.sources') }}">來源清單</a>
</nav>
