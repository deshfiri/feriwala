{{-- The faces of a page (PageFonts), for inside its own <style>. --}}
@foreach ($faces as $face)
    @font-face {
        font-family: '{{ $face['family'] }}';
        src: url('{{ $face['url'] }}') format('{{ $face['format'] }}');
        font-weight: {{ $face['weights'] }};
        font-style: normal;
        font-display: swap;
        unicode-range: {{ $face['range'] }};
    }
@endforeach
