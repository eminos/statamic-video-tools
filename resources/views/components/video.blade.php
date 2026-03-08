{{--
    Video Player Component

    Renders a <video> element with <source> elements for each conversion.
    Publish this file to customize the HTML structure.

    Available variables:
    - $attributes:            ComponentAttributeBag — extra HTML attributes for the <video> tag
    - $sources:               Array of { url, type }
    - $posterUrl:             Poster/thumbnail URL (from video_poster meta), or null
    - $transcript:            Transcript context array:
                                .language      — ISO language code (e.g. "en")
                                .track         — { src, srclang, label, kind, default }
                                .vtt / .vtt_url, .srt / .srt_url, .text / .text_url,
                                .formatted / .formatted_url, .json_url

    Boolean attributes work natively:
    <x-video :asset="$field" controls autoplay muted loop playsinline />

    Poster Glide props (NOT attributes):
    <x-video :asset="$field" :poster-width="800" :poster-quality="80" />

    Track customisation:
    <x-video :asset="$field" track-kind="captions" :track-default="true" />
--}}
@php
    // Known HTML video boolean attributes.
    // When Statamic's Antlers-to-component bridge compiles bare attributes like `controls`,
    // it produces controls="controls" (self-referencing). We normalise these back to bare
    // boolean form so the rendered HTML is clean: `controls` not `controls="controls"`.
    $videoBooleans = ['controls', 'autoplay', 'muted', 'loop', 'playsinline', 'disablepictureinpicture', 'disableremoteplayback'];
    $allAttrs      = $attributes->getAttributes();
    $booleanHtml   = collect($allAttrs)
        ->filter(fn($v, $k) => in_array($k, $videoBooleans, true) && ($v === $k || $v === true || $v === ''))
        ->keys()
        ->implode(' ');
    $regularAttrs  = $attributes->except($videoBooleans)->merge($posterUrl ? ['poster' => $posterUrl] : []);
@endphp
<video {{ $regularAttrs }}{{ $booleanHtml ? ' '.$booleanHtml : '' }}>
    @foreach($sources as $source)
        <source src="{{ $source['url'] }}" type="{{ $source['type'] }}">
    @endforeach
    @if(!empty($transcript['track']))
        @php $track = $transcript['track'] @endphp
        <track kind="{{ $track['kind'] }}" src="{{ $track['src'] }}" srclang="{{ $track['srclang'] }}" label="{{ $track['label'] }}"{{ $track['default'] ? ' default' : '' }}>
    @endif
</video>
