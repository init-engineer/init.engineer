<td class="cell-datetime">
    <a href="{{ route('frontend.social.cards.show', ['id' => $row->id]) }}">
        <div>
            {{-- 文章編號 --}}
            <strong>{{ $row->id }}</strong>
            {{-- 36 進位編號 --}}
            <span>#{{ base_convert($row->id, 10, 36) }}</span>
        </div>
    </a>
</td>

<td>
    {{-- 投稿縮圖 --}}
    <gallery-slideshow wire:ignore src="{{ $row->getPicture() }}"
        image-class="rounded mx-0 d-block w-100 thumb"
        image-style="min-width: 128px; object-fit: contain"
        width="128" height="128"></gallery-slideshow>
</td>

<td class="review-content">
    {{-- 文章內容 --}}
    <a href="{{ route('frontend.social.cards.show', ['id' => $row->id]) }}">
        <p class="mb-0">{{ Str::limit($row->content, 300, '...') }}</p>
    </a>
</td>

<td style="width: 160px; min-width: 160px;">
    {{-- 投票 Vue 元件 --}}
    <review-button wire:ignore cid="{{ $row->id }}"
        @if ($row->my_point !== null) point="{{ $row->my_point > 0 ? 1 : -1 }}" @endif
        @if ($row->my_point !== null || $logged_in_user->isAdmin())
            yes="{{ $row->yes_count }}" no="{{ $row->no_count }}"
        @endif
    ></review-button>
</td>

<td class="cell-datetime">
    {{-- 投稿時間 --}}
    <a href="{{ route('frontend.social.cards.show', ['id' => $row->id]) }}">
        <div>
            <strong>{{ $row->created_at->toDateString() }}</strong>
            <span>{{ $row->created_at->diffForHumans() }}</span>
        </div>
    </a>
</td>
