{{-- Observations fill the hero. The densities sit below the copy on wide screens. --}}
<div data-bayes class="pointer-events-none absolute inset-0 text-sky-600 dark:text-sky-300">
    <svg data-observations aria-hidden="true" class="absolute inset-0 size-full stroke-sky-600 stroke-[3px] opacity-0 motion-safe:transition-opacity motion-safe:duration-300 motion-safe:[&>circle]:transition-opacity dark:stroke-sky-300 lg:stroke-[4.5px]" viewBox="0 0 1000 1000" preserveAspectRatio="none"></svg>
    <svg data-density aria-hidden="true" class="absolute bottom-0 left-0 h-24 w-4/5 overflow-visible opacity-25 lg:h-28 lg:w-[var(--prior-width,58%)]" viewBox="0 0 1000 100" preserveAspectRatio="none" fill="none" stroke="url(#density-brand)">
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
        {{-- Desktop opening fit, visible even before the interactive module arrives. --}}
        <use href="#normal-curve" transform="translate(500 100) scale(1.54545 .48235)" data-prior stroke-width="1.5" stroke-dasharray="5 5" />
        <use href="#normal-curve" data-likelihood transform="translate(773.946 100) scale(1.50231 .49621)" stroke-width="1.7" stroke="url(#density-neutral)" />
        <use href="#normal-curve" data-posterior transform="translate(640.851 100) scale(1.07722 .69202)" stroke-width="2" />
    </svg>
</div>
