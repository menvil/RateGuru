{{--
    The save block on a Duel screen, for a guest: its title and line — none on
    the gate, whose own head says it — then the sign-up drawn shorter, the
    providers and an Email button that opens the email form
    (signup.blade.php), its clicks counted with the screen.
--}}
<section class="rg-game__card rg-game__duel-save" data-testid="game-duel-save">
    @if ($title !== null)
        <p class="rg-game__signup-title" {{ $title->dir() }}>{{ $title }}</p>
    @endif
    @if ($text !== null && ! $text->isEmpty())
        <p class="rg-game__note" {{ $text->dir() }}>{{ $text }}</p>
    @endif
    @include('livewire.games.steps.signup', ['signup' => $save, 'preview' => $preview, 'stepKey' => $stepKey.'-'.$save['screen'], 'intro' => false, 'loginLabel' => null])
</section>
