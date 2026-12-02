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

    <div class="py-10 sm:py-16">
      @if (have_posts())
        @php
          $userId = get_current_user_id();
          $completed = $userId ? get_user_meta($userId, 'cde_completed_lessons', true) : [];
          $seen = array_fill_keys(is_array($completed) ? array_map('intval', $completed) : [], true);
          $currentTag = get_queried_object_id();
        @endphp
        <ul class="divide-y divide-[#624c57] border-y border-[#624c57]">
          @while (have_posts())
            @php
              the_post();
              $lessonId = get_the_ID();
              $item = \App\Support\CdeLessonMetadata::archiveItem($lessonId);
              $family = $item['family'];
            @endphp
            <li class="grid font-sans text-sm/4.5 lg:min-h-47 lg:grid-cols-[34.13%_33.35%_1fr]">
              @if ($family)
                <div class="flex bg-(--family-bg)/80 px-5 py-4 lg:justify-end lg:pt-7 {{ $family['text_color'] === 'black' ? 'text-black' : 'text-white' }}"
                  style="--family-bg: {{ $family['background_color'] ?? 'var(' . $family['color_token'] . ')' }}">
                  <div class="flex items-center gap-3 lg:w-36 lg:flex-col lg:items-start">
                    @include('partials.cde-family-icon', ['family' => $family, 'iconClass' => 'size-10 shrink-0 lg:size-13'])
                    <span class="wrap-anywhere">{{ $family['label'] }}</span>
                  </div>
                </div>
              @endif

              <div class="flex min-w-0 flex-col items-start bg-black/80 px-5 py-4 lg:col-start-2 lg:px-7 lg:pb-5">
                <h2 class="font-serif text-[1.8125rem]/tight font-semibold wrap-anywhere">
                  <a class="hover:underline focus-visible:outline-2 focus-visible:outline-offset-2" href="{{ get_permalink() }}">{{ wp_specialchars_decode(get_the_title(), ENT_QUOTES) }}</a>
                </h2>
                @if ($item['series'] || $item['blocks'])
                  <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-2">
                    @if ($item['series'])
                      <dt class="font-bold">Serie:</dt><dd class="wrap-anywhere">{{ $item['series'] }}</dd>
                    @endif
                    @if ($item['blocks'])
                      <dt class="font-bold">Bloque:</dt><dd class="wrap-anywhere">{{ implode(', ', $item['blocks']) }}</dd>
                    @endif
                  </dl>
                @endif
                @if ($item['production'] || $userId)
                  <div class="mt-auto flex flex-wrap gap-x-9 gap-y-3 pt-5">
                    @if ($item['production'])
                      <span class="flex flex-col items-center gap-1">
                        <x-icon :name="$item['production']['icon']" class="size-6" aria-hidden="true" />
                        {{ $item['production']['label'] }}
                      </span>
                    @endif
                    @if ($userId)
                      <span class="flex flex-col items-center gap-1">
                        @if (isset($seen[$lessonId]))
                          <x-coolicon-show class="size-6" aria-hidden="true" /> Vista
                        @else
                          <x-coolicon-hide class="size-6" aria-hidden="true" /> No vista
                        @endif
                      </span>
                    @endif
                  </div>
                @endif
              </div>

              <div class="min-w-0 bg-black/80 px-5 pb-5 lg:border-l lg:border-[#624c57] lg:px-8 lg:py-4">
                <ul aria-label="Etiquetas de la lección" class="flex flex-wrap gap-x-5 gap-y-3 lg:max-w-72">
                  @foreach ($item['tags'] as $tag)
                    <li class="max-w-full">
                      <a href="{{ $tag['url'] }}" @if ($tag['id'] === $currentTag) aria-current="page" @endif
                        class="block rounded-lg border border-[#624c57] px-2.5 py-2 wrap-anywhere hover:border-current focus-visible:outline-2 focus-visible:outline-offset-2">{{ $tag['name'] }}</a>
                    </li>
                  @endforeach
                </ul>
              </div>
            </li>
          @endwhile
        </ul>
        <div class="mx-auto mt-8 max-w-4xl px-5 font-sans [&_.nav-links]:flex [&_.nav-links]:flex-wrap [&_.nav-links]:gap-3 [&_.page-numbers]:p-2 [&_a:hover]:underline">
          {!! get_the_posts_pagination(['prev_text' => 'Anterior', 'next_text' => 'Siguiente', 'screen_reader_text' => 'Páginas de lecciones']) !!}
        </div>
      @else
        <p class="mx-auto max-w-4xl px-5">Aún no hay lecciones publicadas con esta etiqueta.</p>
      @endif
    </div>
  </div>
@endsection
