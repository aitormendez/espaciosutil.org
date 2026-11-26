@extends('layouts.app')

@section('content')
  <div class="bg-morado5/90 text-blanco">
    <header class="border-gris3 border-b px-5 py-12 text-center sm:py-18">
      <p class="text-morado1 mb-3 font-sans text-sm tracking-wide uppercase">Etiqueta de lecciones del CDE</p>
      <h1 class="mx-auto max-w-4xl text-4xl leading-tight text-balance sm:text-6xl">{{ single_term_title('', false) }}</h1>
      @if (term_description())
        <div class="mx-auto mt-5 max-w-2xl font-sans text-lg text-pretty">{!! wp_kses_post(term_description()) !!}</div>
      @endif
    </header>

    <div class="mx-auto max-w-4xl px-5 py-10 sm:px-8 sm:py-16">
      @if (have_posts())
        <ul class="border-gris3 divide-gris3 divide-y border-y">
          @while (have_posts())
            @php
              the_post();
              $series = \App\Support\CdeLessonMetadata::seriesName(get_the_ID());
            @endphp
            <li>
              <a href="{{ get_permalink() }}" class="group block py-5 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-current">
                @if ($series)
                  <span class="text-morado1 mb-1 block font-sans text-sm">{{ $series }}</span>
                @endif
                <span class="text-2xl leading-tight text-pretty group-hover:underline group-focus-visible:underline sm:text-3xl">{{ wp_specialchars_decode(get_the_title(), ENT_QUOTES) }}</span>
              </a>
            </li>
          @endwhile
        </ul>
        <div class="mt-8 font-sans [&_.nav-links]:flex [&_.nav-links]:flex-wrap [&_.nav-links]:gap-3 [&_.page-numbers]:p-2 [&_a:hover]:underline">
          {!! get_the_posts_pagination(['prev_text' => 'Anterior', 'next_text' => 'Siguiente', 'screen_reader_text' => 'Páginas de lecciones']) !!}
        </div>
      @else
        <p>Aún no hay lecciones publicadas con esta etiqueta.</p>
      @endif
    </div>
  </div>
@endsection
