{{-- A recognised video plays inside the page; any other link opens in a new tab. --}}
@if($video)
    <div class="embed-frame embed-video"><iframe src="{{ $video['src'] }}" title="Video: {{ $title }}" data-video-player="{{ $video['provider'] }}" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>
    <a class="embed-fallback" href="{{ $url }}" target="_blank" rel="noopener noreferrer">Video not playing? Open it in a new tab</a>
@elseif($url && str_starts_with($url, 'https://'))
    <a class="{{ $buttonClass ?? 'button' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer">Open video <span class="sr-only">in a new tab</span></a>
@endif
