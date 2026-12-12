{{-- Confine the hover lens to the part of the hero where the square grid dominates. --}}
<div data-bayes class="pointer-events-none absolute inset-0 text-sky-600 dark:text-sky-300">
    <div class="absolute inset-x-0 bottom-0 h-[46%] max-h-[352px] [mask-image:linear-gradient(to_top,black_132px,transparent)]">
        <svg data-observations aria-hidden="true" class="size-full stroke-sky-600 stroke-[4.5px] opacity-0 motion-safe:transition-opacity motion-safe:duration-300 dark:stroke-sky-300" stroke-opacity=".22" viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
    </div>
    <svg data-density aria-hidden="true" class="absolute bottom-0 left-0 h-20 w-[92%] overflow-visible opacity-25 lg:h-[124px] lg:w-[calc(50%+7rem)]" viewBox="0 0 1000 100" preserveAspectRatio="none" fill="none" stroke="url(#density-brand)">
        <defs>
            {{-- Ease each stroke into the divider over its last standard deviation. --}}
            @foreach (['brand' => 'text-sky-600 dark:text-sky-300', 'neutral' => 'text-[#626779] dark:text-[#c2c7d3]'] as $id => $color)
                <linearGradient id="density-{{ $id }}" class="{{ $color }}">
                    <stop offset="0" stop-color="currentColor" stop-opacity="0" />
                    <stop offset="0.125" stop-color="currentColor" />
                    <stop offset="0.875" stop-color="currentColor" />
                    <stop offset="1" stop-color="currentColor" stop-opacity="0" />
                </linearGradient>
            @endforeach
            @php
                $points = [];
                for ($x = -400; $x <= 400; $x += 5) {
                    $points[] = $x.','.round(-100 * exp(-0.5 * ($x / 100)**2), 2);
                }
            @endphp
            <polyline id="normal-curve" points="{{ implode(' ', $points) }}" vector-effect="non-scaling-stroke" stroke-linejoin="round" />
        </defs>
        {{-- Fixed full-data fit from the penguins example, on a 161–211 mm axis.
             Each normal has the same area. See tests/js/landing-bayes.test.mjs. --}}
        <use href="#normal-curve" data-prior transform="translate(460 100) scale(1.7 .48235)" stroke-width="1.5" stroke-dasharray="5 5" />
        <use href="#normal-curve" data-likelihood transform="translate(800.151 100) scale(.93682 .87530)" stroke-width="1.7" stroke="url(#density-neutral)" />
        <use href="#normal-curve" data-posterior transform="translate(720.917 100) scale(.82048 .99941)" stroke-width="2" />
    </svg>
</div>
