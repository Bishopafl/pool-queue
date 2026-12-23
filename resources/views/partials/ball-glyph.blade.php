@php
    /**
     * The big group symbol on a live card: a solid 1-ball, a striped 10-ball,
     * a plain cue ball for an open table, or the 9-ball for nine-ball.
     * Pure CSS, no images. Decorative: the group name is always printed beside it.
     */
    $kind = $kind ?? 'open';
    $number = ['solids' => 1, 'stripes' => 10, 'nine' => 9][$kind] ?? null;
@endphp
<span class="tm-ball tm-ball--{{ $kind }}" aria-hidden="true">@if ($number)<span class="tm-ball__num">{{ $number }}</span>@endif</span>
