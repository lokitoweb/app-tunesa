{{-- «Powered by …»: quién desarrolló el sistema (Marca y app › Créditos del desarrollador, solo Super Admin) --}}
@if($credit)
    <span class="{{ $class }}">{{ $credit['label'] }}
        @if($credit['url'])
            <a href="{{ $credit['url'] }}" target="_blank" rel="noopener noreferrer">{{ $credit['name'] }}</a>
        @else
            <b>{{ $credit['name'] }}</b>
        @endif
    </span>
@endif
