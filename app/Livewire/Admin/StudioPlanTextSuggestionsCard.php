<?php

namespace App\Livewire\Admin;

use App\Actions\Studio\EndOutdatedStudioThreadsAction;
use App\Actions\Studio\RequestStudioImageAnalysisAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPostTextGenerationStatus;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Exceptions\Studio\CannotRequestStudioImageAnalysisException;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Queries\Studio\StudioPlanThreadQuery;
use App\Support\StudioAi\StudioLanguage;
use App\Support\StudioAi\StudioPostBriefs;
use App\Support\StudioAi\StudioPostTextContext;
use App\Support\StudioAi\StudioPostWriter;
use App\Support\StudioAi\StudioThreadWriter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Generate post and the title and description options, on the editor's Post
 * step (docs/architecture/studio-plans.md, "Post text suggestions" and "The
 * editor"), about the media the step shows — drawn in the places the step's
 * Post text card keeps for them: Generate post in its header, the titles over
 * the page's Final title and the descriptions over its Final description.
 *
 * Generate post writes the whole post with one button: the post's request
 * from its media — the analysis, and the title and description options, one
 * paid request through RequestStudioImageAnalysisAction — and, once it has
 * written them, the thread: the card says so to the plan's editor
 * (WRITTEN_EVENT), which puts the first title in the draft when none is
 * typed or chosen — or in place of one an earlier Generate post put there —
 * and has the thread asked for. It asks first when the thread would replace
 * comments. A thread written for the post as it was before a save, a new
 * analysis or a change of a Persona, which the plan can no longer take in,
 * is said to be out of date, with Write the thread again
 * (StudioPlanThreadQuery). Media just kept on the page goes the same
 * way once its own request — asked the moment it was kept, or by the media
 * queue for a video — has written, replacing no comment. A request already
 * on its way is waited for, never sent twice; one lost on its way is
 * replaced only once it is stale.
 *
 * Then the options: the newest batch written for the media and the analysis
 * the plan has now, in the post's language, its titles and, first among its
 * descriptions, No description — what a post has until one is chosen. Write
 * again writes the options again — the analysis with them, a paid request —
 * without the thread; Try again does after a failure. A new batch takes the
 * place of the one before; the earlier ones stay stored, but are shown no
 * more, and neither is a batch written in another language than the post's.
 *
 * The post's language is saved the moment it is chosen, and the editor says
 * so here (LANGUAGE_EVENT): once it has stayed LANGUAGE_SETTLES_MS, the post
 * is written again in it (rewrite()) — the options with the analysis, then
 * the thread, which replaces unasked only a discussion nobody changed since
 * it was taken in (REWRITE_CACHE). What is on its way meanwhile finishes,
 * but what it wrote in the language the post had never goes on: a request
 * that wrote the options in it asks for no thread, and a thread on its way in
 * it is ended (EndOutdatedStudioThreadsAction). One request
 * waiting when the language was chosen is written in the new one, read when
 * it is sent, and goes on as written in it. While the post is written again,
 * the lists say so in its language.
 *
 * Choosing a title or a description hands it to the editor's draft
 * (`use-studio-suggestion`), as typing it would: nothing is saved, nothing
 * else changes, and the final texts stay the editor's to edit and to save
 * with Save draft. A batch written for another photo or analysis, or in
 * another language than the post's, is shown no more and used never. While
 * another post is written from the media it looks as the first did: the
 * lists wait over placeholders, the batch before kept aside and never used
 * meanwhile — back, usable, if the request fails — and the page's final
 * fields are held read-only (the `rgStudioPost` store's `writing`, which the
 * media's analysis line follows too): what lands may replace them.
 *
 * A component of its own, so that while the post's request, or its thread,
 * is on its way it alone is read again every few seconds, never the editor,
 * whose draft is left as typed. It is drawn afresh for every media, and every
 * request checks that the viewer may still manage plans.
 */
final class StudioPlanTextSuggestionsCard extends Component
{
    /** Seconds between reads while the request is on its way. */
    public const POLL_SECONDS = 3;

    /**
     * Said by the plan's editor once it saved the draft for a Write again
     * that asked it to: the options are asked for now.
     */
    public const GENERATE_EVENT = 'studio-text-suggestions-generate';

    /**
     * Said by the plan's editor once it saved the draft for a Generate post
     * that asked it to — the post's language not saved yet: Generate post
     * goes on now.
     */
    public const POST_EVENT = 'studio-post-generate';

    /**
     * Said to the plan's editor once the post's request Generate post — or
     * media kept on the page — waited for has written the options: the
     * attempt. Whether its thread may replace the discussion's comments is
     * never said with it: the card keeps that on the server
     * (REPLACES_SESSION), where the editor reads it (replacingConfirmed()).
     */
    public const WRITTEN_EVENT = 'studio-post-written';

    /**
     * Where the card keeps, by plan, the attempt whose thread may replace the
     * discussion's comments, and the discussion that was: the attempt
     * Generate post sent once that was asked and answered here
     * (confirmPost()), for the comments the question showed. Taken once, by
     * that attempt alone; a comment saved since makes it no word at all.
     */
    public const REPLACES_SESSION = 'rg-admin-studio-post-replaces';

    /**
     * Said by the plan's editor once it saved a language just chosen for the
     * post (EditsStudioPlan::updatedPostLanguage()): the post is written
     * again in it once it has settled.
     */
    public const LANGUAGE_EVENT = 'studio-post-language-chosen';

    /**
     * How long, in milliseconds, a language chosen stays chosen before the
     * post is written again in it: each change starts the wait again, so
     * going through the list costs nothing, and only the last one is written
     * in.
     */
    public const LANGUAGE_SETTLES_MS = 2500;

    /**
     * Where the card keeps, by plan, by the page the language was chosen on
     * (`pageKey`) and by the attempt that writes the post again in it, that
     * language: the attempt's thread may replace a discussion nobody changed
     * since it was taken in (StudioPlanThreadQuery::untouched()) — its alone,
     * on that page alone, taken once (rewritingFor()). By it the card also
     * knows its own attempt again when the answer that asked for it never
     * reached the page (check()). Each attempt's is kept apart, so of two
     * requests at once neither ends the other's, and for as long as a session
     * lasts: a tab may sleep before it goes on.
     */
    private const REWRITE_CACHE = 'rg-admin-studio-post-rewrite';

    #[Locked]
    public int $planId = 0;

    /** The page this card is drawn on (EditsStudioPlan::$pageKey): what the post written again may do is that page's alone. */
    #[Locked]
    public string $pageKey = '';

    /** The saved media the editor showed: the one the post is written from. */
    #[Locked]
    public ?int $imageAssetId = null;

    /**
     * The post's request this card waits for before the thread is asked
     * for: its attempt id, '' for the next one of this media — a video's,
     * asked for once processing made its poster — and none for nothing to go
     * on to.
     */
    #[Locked]
    public ?string $awaiting = null;

    /** Whether Generate post is asking before its thread replaces the discussion. */
    #[Locked]
    public bool $confirmingPost = false;

    /** The discussion as the question showed it (StudioPlanDiscussionEditor::discussionFingerprint()): what the answer is about. */
    #[Locked]
    public ?string $askedAbout = null;

    /**
     * When the language chosen last is taken to have settled, in
     * milliseconds since the epoch: nothing goes on before, and the post is
     * written again in it after. None while no change waits.
     */
    #[Locked]
    public ?int $settlesAt = null;

    /** The language saved when the wait started: the post is written again in it only while the plan still has it. */
    #[Locked]
    public ?string $settlesIn = null;

    /**
     * The language the post is to be written again in, its choice having
     * settled: until a request in it is asked for, one already on its way is
     * waited out, or there turns out to be nothing to write again. None
     * otherwise.
     */
    #[Locked]
    public ?string $rewriteLanguage = null;

    /**
     * The attempt the post written again queued itself — the only one its
     * thread follows, and whose thread may replace an unchanged discussion
     * (REWRITE_CACHE). Another that takes its place, an options-only Write
     * again or Try again or another tab's, goes on to none of that.
     */
    #[Locked]
    public ?string $rewriteAttempt = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage-studio-plans'), 403);
    }

    /**
     * @param  int  $planId  0 on a new publication, before a photo has made its Draft
     * @param  bool  $afterMedia  the media was kept on the page just now: its post's request goes on to the thread, replacing no comment
     */
    public function mount(int $planId = 0, ?int $imageAssetId = null, bool $afterMedia = false, string $pageKey = ''): void
    {
        $this->planId = $planId;
        $this->imageAssetId = $imageAssetId;
        $this->pageKey = $pageKey;

        if (! $afterMedia || $planId === 0 || $imageAssetId === null || ! $this->configured()) {
            return;
        }

        $analysis = StudioPlanImageAnalysis::query()->where('studio_plan_id', $planId)->first();
        $this->awaiting = $analysis !== null && $analysis->isFor($imageAssetId) && $analysis->status !== StudioImageAnalysisStatus::Failed
            ? $analysis->attempt_id
            : '';
    }

    /**
     * Generate post: the post written from its media, then its thread. Asks
     * first when the discussion has comments, since the new thread replaces
     * them all.
     */
    public function generatePost(): void
    {
        $this->confirmingPost = false;

        if (! $this->configured()) {
            $this->toast('Thread generation is not configured, so Generate post is off. Write again writes the titles and descriptions alone.');

            return;
        }

        $plan = $this->writablePlan();

        if ($plan === null) {
            return;
        }

        // A plan past its Draft is said to be by the request, never asked about first.
        if ($plan->isDraft() && $plan->discussionNodes()->exists()) {
            $this->confirmingPost = true;
            $this->askedAbout = StudioPlanDiscussionEditor::discussionFingerprint((int) $plan->id);

            return;
        }

        $this->writePost($plan, replaces: false);
    }

    /** The answer to the question Generate post asked, and only that: never a way around it. */
    public function confirmPost(): void
    {
        if (! $this->confirmingPost) {
            return;
        }

        $this->confirmingPost = false;
        $plan = $this->writablePlan();

        if ($plan !== null) {
            $this->writePost($plan, replaces: true);
        }

        $this->askedAbout = null;
    }

    public function closeConfirmation(): void
    {
        $this->confirmingPost = false;
        $this->askedAbout = null;
    }

    /** The editor saved the draft for Generate post: it goes on now. */
    #[On(self::POST_EVENT)]
    public function generatePostOnceSaved(mixed $planId = null): void
    {
        if ((int) $planId === $this->planId) {
            $this->generatePost();
        }
    }

    /**
     * Write again, or Try again: the options written from the media again —
     * the analysis with them — without the thread.
     */
    public function generate(): void
    {
        $plan = $this->writablePlan();

        if ($plan !== null) {
            $this->request($plan);
        }
    }

    /** The editor saved the draft for Write again: the options are asked for now. */
    #[On(self::GENERATE_EVENT)]
    public function generateOnceSaved(mixed $planId = null): void
    {
        if ((int) $planId === $this->planId) {
            $this->generate();
        }
    }

    /**
     * A language was just chosen, and saved, on the page: the post is written
     * again in it once it has stayed chosen for LANGUAGE_SETTLES_MS (check())
     * — the language saved, carried with the wait, so a newer one saved
     * meanwhile is never written in on this one's account. Every change
     * starts the wait again. A page drawn again within the wait writes
     * nothing by itself: its lists say what language the options were written
     * in, with Write in the post's language.
     */
    #[On(self::LANGUAGE_EVENT)]
    public function languageChosen(mixed $planId = null, mixed $language = null): void
    {
        if ($this->planId === 0 || $this->imageAssetId === null || ! is_numeric($planId) || (int) $planId !== $this->planId || ! is_string($language) || $language === '') {
            return;
        }

        $this->waitToSettle($language);
    }

    /** The post written again in this language once it has stayed the plan's for LANGUAGE_SETTLES_MS (check()). */
    private function waitToSettle(string $language): void
    {
        $this->settlesAt = CarbonImmutable::now()->getTimestampMs() + self::LANGUAGE_SETTLES_MS;
        $this->settlesIn = $language;
    }

    /**
     * Read again every few seconds while the post's request, or its thread,
     * is on its way — and once a language just chosen should have settled:
     * once the request this card waits for has written the options in the
     * post's language, the plan's editor is told, and asks for the thread. A
     * request of this media asked for since — Write again, a second tab, the
     * media queue's for a video — is waited for in its place; one that failed,
     * or media changed, goes on to nothing; one that wrote in a language the
     * post no longer has never goes on, and the post is written again in its
     * language when one was just chosen here (rewrite()). Nothing goes on at
     * all while a language just chosen may still change.
     *
     * An answer may never reach the page: Livewire drops a poll's for a call
     * made while it is on its way, which is then sent from the page as it
     * was. The post written again may have been asked for by then, and the
     * page knows nothing of it: the card waits for it as if the answer had
     * come, whatever it was waiting for before.
     */
    public function check(): void
    {
        $now = CarbonImmutable::now();

        if ($this->settlesAt !== null) {
            if ($now->getTimestampMs() < $this->settlesAt) {
                return;
            }

            $language = $this->settlesIn;
            $saved = StudioPlan::query()->whereKey($this->planId)->value('language');
            $this->settlesAt = null;
            $this->settlesIn = null;

            // Written again only in the language this wait was for, while the plan still has it. One saved since —
            // this page's, its own word on its way, or one whose word never reached this card — is waited for in
            // its turn, as long as any other: nothing is ended or asked for in a language that has not settled.
            if (is_string($saved) && $saved !== $language) {
                $this->waitToSettle($saved);

                return;
            }

            if ($language !== null) {
                $this->rewriteLanguage = $language;
                $this->endOutdatedThreads();
            }
        }

        if ($this->awaiting === null && $this->rewriteLanguage === null) {
            return;
        }

        $plan = StudioPlan::query()->with(['imageAnalysis', 'imageAsset'])->find($this->planId);

        if ($plan === null || ! $plan->isDraft() || $plan->image_asset_id === null || $plan->image_asset_id !== $this->imageAssetId) {
            $this->awaiting = null;
            $this->rewriteLanguage = null;
            $this->endRewrite();

            return;
        }

        $analysis = $plan->imageAnalysis !== null && $plan->imageAnalysis->isFor($this->imageAssetId) ? $plan->imageAnalysis : null;

        if ($analysis === null) {
            // Never written from: nothing to write again. A video's poster is analysed once processing has
            // made it — in the language the plan has by then — and waited for meanwhile.
            $this->rewriteLanguage = null;

            if (! in_array(self::mediaOf($plan->imageAsset, null, true, $now), ['processing', 'awaiting'], true)) {
                $this->awaiting = null;
            }

            return;
        }

        // Asked for by this page, in an answer that never reached it: its language waits no more to be asked for,
        // one chosen since still does.
        $askedIn = $this->rewriteWord($analysis->attempt_id);

        if ($askedIn !== null && $analysis->attempt_id !== $this->rewriteAttempt) {
            $this->awaiting = $analysis->attempt_id;
            $this->rewriteAttempt = $analysis->attempt_id;
            $this->rewriteLanguage = $this->rewriteLanguage === $askedIn ? null : $this->rewriteLanguage;
        }

        // The post written again goes on from its own attempt alone: another that took its place — Write again,
        // Try again, another tab's — goes on to no thread of its, and never takes its word.
        if ($this->rewriteAttempt !== null && $analysis->attempt_id !== $this->rewriteAttempt) {
            $this->awaiting = null;
            $this->endRewrite();

            return;
        }

        // Attempts of the same media only ever move forward: a newer one is waited for in its place —
        // what was answered for the one before stays that one's: a newer one, maybe the options alone,
        // replaces no comment on that word. One on its way is waited for, never another asked for beside it —
        // and one this card does not wait for, Write again's or another tab's, only waited out by the post
        // written again: it goes on to no thread of its own.
        $awaited = $this->awaiting !== null;

        if ($awaited) {
            $this->awaiting = $analysis->attempt_id;
        }

        if ($analysis->isUnderway($now)) {
            return;
        }

        $this->awaiting = null;
        $completed = $analysis->status === StudioImageAnalysisStatus::Completed;
        $written = $completed
            ? StudioPlanTextGeneration::query()->where('studio_plan_id', $plan->id)->where('attempt_id', $analysis->attempt_id)
                ->where('status', StudioPostTextGenerationStatus::Completed)->first()
            : null;

        // Written in the post's language — read when the request was sent: its thread is asked for, as the
        // request waited for asks it; the word to replace an unchanged discussion is the post written
        // again's own, given when it asked (rewrite()), never another request's.
        if ($awaited && $completed && ($written === null || $written->writtenIn($plan->language))) {
            $this->rewriteLanguage = null;
            $this->rewriteAttempt = null;
            $this->dispatch(self::WRITTEN_EVENT, planId: $this->planId, attemptId: $analysis->attempt_id);

            return;
        }

        // Asked for in the language the post has, but sent while it had another: still to be written in it.
        if ($completed && $askedIn === $plan->language) {
            $this->rewriteLanguage = $askedIn;
        }

        // Failed, or written in a language the post no longer has: the post written again's word goes with it.
        $this->endRewrite();

        // Failed, written in a language the post no longer has, or no request of this card's: it goes on to
        // nothing — the post written again looks for itself at what there is.
        if ($this->rewriteLanguage !== null) {
            $this->rewrite($plan, $analysis);
        }
    }

    /** The post written again goes on no more from its attempt: its word is forgotten. */
    private function endRewrite(): void
    {
        if ($this->rewriteAttempt !== null) {
            Cache::forget(self::rewriteKey($this->planId, $this->pageKey, $this->rewriteAttempt));
        }

        $this->rewriteAttempt = null;
    }

    /**
     * The post written again in the language the plan has now, once a
     * language chosen here has settled — whatever is not in it yet, from what
     * there is to write again. Threads still on their way in another
     * language, or from another analysis, are ended first: they could never
     * be taken in. Options written in another language are written again —
     * the analysis with them, a paid request — and waited for, their thread
     * following (REWRITE_CACHE). Options in the post's language already —
     * the language chosen back before anything was written again — are kept,
     * and only a thread taken in in another language, with none on its way,
     * is asked for again. Media never written from, or whose request failed
     * with nothing written, has nothing to write again: its language is
     * simply saved.
     *
     * The options are looked at as the lists show them (batchesOf()): written
     * again only when none of the media and analysis is in the post's
     * language. Nothing is asked for once the plan has another language than
     * the one that settled: that one is waited for to settle in its turn. A
     * request already
     * on its way when it asks, another tab's, is only waited out: never taken
     * for the post written again's own, whose thread and word it never gets.
     */
    private function rewrite(StudioPlan $plan, StudioPlanImageAnalysis $analysis): void
    {
        $language = $this->rewriteLanguage;
        $this->rewriteLanguage = null;

        if ($language === null || ! app(StudioPostWriter::class)->isConfigured()) {
            return;
        }

        // Another language saved while what was on its way was waited out: it settles in its turn first.
        if ($plan->language !== $language) {
            $this->waitToSettle($plan->language);

            return;
        }

        ['current' => $current, 'elsewhere' => $elsewhere] = self::batchesOf($plan, StudioPostTextContext::of($plan->image_asset_id, $analysis));

        if ($current === null && $elsewhere !== null) {
            $asked = $this->request($plan);

            if ($asked === null) {
                return;
            }

            if (! $asked['queued']) {
                $this->rewriteLanguage = $language;

                return;
            }

            // Its thread follows once it has written, when threads are written at all.
            if ($this->configured()) {
                $this->awaiting = $asked['analysis']->attempt_id;
                $this->rewriteAttempt = $asked['analysis']->attempt_id;
                $this->giveRewriteWord($asked['analysis']->attempt_id, $language);
            }

            return;
        }

        if ($current === null) {
            return;
        }

        $threads = app(StudioPlanThreadQuery::class);

        if ($this->configured() && $threads->takenIn($plan)['otherLanguage'] !== null && $threads->progress($plan, CarbonImmutable::now())['phase'] !== 'writing') {
            $this->giveRewriteWord($current->attempt_id, $language);
            $this->dispatch(self::WRITTEN_EVENT, planId: $this->planId, attemptId: $current->attempt_id);
        }
    }

    /** The post written again's word, kept on the server for this attempt on this page (rewritingFor()). */
    private function giveRewriteWord(string $attemptId, string $language): void
    {
        if ($this->pageKey !== '') {
            Cache::put(self::rewriteKey($this->planId, $this->pageKey, $attemptId), $language, CarbonImmutable::now()->addMinutes((int) config('session.lifetime')));
        }
    }

    /** The language this page asked for that attempt in, to write the post again; none when it did not, or has gone on from it. */
    private function rewriteWord(string $attemptId): ?string
    {
        $language = $this->pageKey !== '' ? Cache::get(self::rewriteKey($this->planId, $this->pageKey, $attemptId)) : null;

        return is_string($language) ? $language : null;
    }

    /** Where the word of this page's attempt is kept (REWRITE_CACHE). */
    public static function rewriteKey(int $planId, string $pageKey, string $attemptId): string
    {
        return self::REWRITE_CACHE.':'.$planId.':'.$pageKey.':'.$attemptId;
    }

    /**
     * The batches of options written for the media and the analysis the plan
     * has now, as the lists show them and as the post written again decides
     * by: the newest in the post's language (`current`) and how many there
     * are of those (`set`), and — with none — the newest written in another
     * (`elsewhere`). A batch that kept no language was written in the
     * project's default (StudioPlanTextGeneration::writtenIn()).
     *
     * @return array{current: ?StudioPlanTextGeneration, set: int, elsewhere: ?StudioPlanTextGeneration}
     */
    private static function batchesOf(StudioPlan $plan, ?StudioPostTextContext $context): array
    {
        if ($context === null || ! $context->complete) {
            return ['current' => null, 'set' => 0, 'elsewhere' => null];
        }

        $written = StudioPlanTextGeneration::query()->where('studio_plan_id', $plan->id)->where('status', StudioPostTextGenerationStatus::Completed)->orderByDesc('id')->get()
            ->filter(fn (StudioPlanTextGeneration $generation): bool => $generation->isFor($context->imageAssetId, $context->analysisHash))
            ->values();
        $own = $written->filter(fn (StudioPlanTextGeneration $generation): bool => $generation->writtenIn($plan->language))->values();

        return ['current' => $own->first(), 'set' => $own->count(), 'elsewhere' => $own->isEmpty() ? $written->first() : null];
    }

    /**
     * The language chosen has settled: threads still on their way in another
     * language, or from another analysis, could never be taken in — ended at
     * once (EndOutdatedStudioThreadsAction), so one still
     * waiting is never sent, and none stands in the way of the thread in the
     * post's language, whichever request it follows.
     */
    private function endOutdatedThreads(): void
    {
        $plan = StudioPlan::query()->find($this->planId);

        if ($plan === null || ! $plan->isDraft()) {
            return;
        }

        try {
            app(EndOutdatedStudioThreadsAction::class)->handle($this->admin(), $plan);
        } catch (CannotManageStudioPlanException) {
            // Closed, gone or no longer the administrator's to manage: what check() finds says so.
        }
    }

    /**
     * Whether the thread of this attempt is the one of the post written
     * again in a language just chosen (REWRITE_CACHE) — so it may replace a
     * discussion nobody changed since it was taken in. Taken by that attempt
     * alone, on the page the language was chosen on alone, once: another
     * page of the plan leaves it be.
     */
    public static function rewritingFor(int $planId, string $attemptId, string $pageKey): bool
    {
        return $pageKey !== '' && Cache::pull(self::rewriteKey($planId, $pageKey, $attemptId)) !== null;
    }

    /** The thread was asked for on the page: drawn again, to show it on its way. */
    #[On(StudioPlanDiscussionEditor::ASKED_EVENT)]
    public function threadAsked(mixed $planId = null): void {}

    /**
     * The plan was saved or drawn again on the page: drawn again here too —
     * unless it was the votes, which change nothing here.
     */
    #[On(StudioPlanDiscussionEditor::VERSION_EVENT)]
    #[On(StudioPlanDiscussionEditor::RELOAD_EVENT)]
    #[Renderless]
    public function planMoved(mixed $source = null): void
    {
        if (! in_array($source, [StudioPlanPostVotesEditor::SOURCE, StudioPlanDiscussionVotesEditor::SOURCE], true)) {
            $this->forceRender();
        }
    }

    /**
     * A field set on a request that also carries another editor's write is
     * drawn too: the listener above is renderless (#[Renderless]), which
     * Livewire honours only when a request carries nothing else.
     */
    public function updated(): void
    {
        $this->forceRender();
    }

    public function useTitle(mixed $generationId, mixed $index): void
    {
        $this->use('title', $generationId, $index);
    }

    public function useDescription(mixed $generationId, mixed $index): void
    {
        $this->use('description', $generationId, $index);
    }

    /**
     * No description: the draft's description emptied, as clearing it would
     * — what most posts have. An option of the batch shown, held to the same
     * checks as its texts: chosen from a batch written for an earlier photo
     * or analysis, it empties nothing.
     */
    public function useNoDescription(mixed $generationId = null): void
    {
        if ($this->freshBatch($generationId) !== null) {
            $this->dispatch('use-studio-suggestion', field: 'description', text: '');
        }
    }

    public function render(): View
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with(['imageAnalysis', 'imageAsset'])->find($this->planId) : null;
        $now = CarbonImmutable::now();
        $analysis = $plan?->imageAnalysis !== null && $plan->imageAnalysis->isFor($plan->image_asset_id) ? $plan->imageAnalysis : null;
        $context = $plan !== null ? StudioPostTextContext::of($plan->image_asset_id, $analysis) : null;
        // The options need the post's request alone; Generate post, the thread's too.
        $postConfigured = app(StudioPostWriter::class)->isConfigured();
        $configured = $this->configured();

        $state = match (true) {
            $this->planId === 0 => 'no_image',
            $plan === null => 'gone',
            $plan->image_asset_id === null && $this->imageAssetId === null => 'no_image',
            $plan->image_asset_id !== $this->imageAssetId => 'changed',
            default => 'ready',
        };

        $phase = $state === 'ready' ? self::phaseOf($analysis, $now) : null;
        $language = $plan !== null ? $plan->language : StudioLanguage::default();
        // Only what is written in the post's language is shown: a batch in another is never current.
        ['current' => $batch, 'set' => $set, 'elsewhere' => $elsewhere] = $state === 'ready'
            ? self::batchesOf($plan, $context)
            : ['current' => null, 'set' => 0, 'elsewhere' => null];
        $thread = $state === 'ready'
            ? [...app(StudioPlanThreadQuery::class)->progress($plan, $now), ...array_intersect_key(app(StudioPlanThreadQuery::class)->takenIn($plan), array_flip(['otherLanguage', 'untouched']))]
            : ['phase' => 'none', 'comments' => 0, 'error' => null, 'otherLanguage' => null, 'untouched' => false];
        $media = $state === 'ready' ? self::mediaOf($plan->imageAsset, $analysis, $configured, $now) : 'none';
        // A language just chosen, still settling or settled: the post is about to be written again in it.
        $languageChanged = $this->settlesAt !== null || $this->rewriteLanguage !== null;
        // A post's request on its way: what lands may replace the final fields, read-only meanwhile — never while a
        // language just chosen settles, nor while a video is still processed, which the card may wait for for minutes.
        $requesting = $phase === 'queued' || $phase === 'running';
        // The lists wait for a request on its way — or about to be, in a language just chosen.
        $writing = $requesting || ($languageChanged && $elsewhere !== null && $postConfigured);

        return view('livewire.admin.studio-plan-text-suggestions-card', [
            'state' => $state,
            'phase' => $phase,
            'error' => $phase === 'failed' ? ($analysis->error_code ?? StudioImageAnalysisError::UnexpectedFailure)->message() : null,
            'configured' => $configured,
            'postConfigured' => $postConfigured,
            // Waiting to ask for the thread: Generate post is on its way, or the post is about to be written again
            // in a language just chosen. A request on its way alone may still be joined.
            'chaining' => $this->awaiting !== null || $languageChanged,
            // Written in the post's language now, the language just chosen: the lists say so while it is.
            'rewritingIn' => $batch === null && ($elsewhere !== null || $languageChanged) && $writing ? StudioLanguage::name($language) : null,
            // Options of this media and analysis written in another language only, nothing written again in the post's.
            'elsewhere' => $elsewhere !== null ? StudioLanguage::name($elsewhere->writtenLanguage()) : null,
            // When a language just chosen is taken to have settled: the browser asks once it has.
            'settlesInMs' => $this->settlesAt !== null ? max(0, $this->settlesAt - $now->getTimestampMs()) : null,
            // As many placeholders as the request writes options.
            'titleCount' => StudioPostBriefs::titleOptions(),
            'descriptionCount' => StudioPostBriefs::descriptionOptions(),
            'draft' => $plan?->isDraft() === true,
            'media' => $media,
            'writing' => $writing,
            'requesting' => $requesting,
            'thread' => $thread,
            'threadLanguageName' => is_string($thread['otherLanguage']) ? StudioLanguage::name($thread['otherLanguage']) : null,
            'planLanguage' => $language,
            'languageName' => StudioLanguage::name($language),
            'batch' => $batch === null ? null : [
                'id' => (int) $batch->id,
                'set' => $set,
                'titles' => array_values(array_filter((array) $batch->titles, is_string(...))),
                'descriptions' => array_values(array_filter((array) $batch->descriptions, is_string(...))),
                'language' => is_string($batch->language) && $batch->language !== '' ? $batch->language : null,
                'languageName' => is_string($batch->language) && $batch->language !== '' ? StudioLanguage::name($batch->language) : null,
            ],
            'polling' => $writing || $this->awaiting !== null || $languageChanged || $thread['phase'] === 'writing' || $media === 'processing' || $media === 'awaiting',
        ]);
    }

    /**
     * Where the request for this photo is: never asked, on its way, ended
     * without a result, or lost on its way; done when it has written.
     */
    private static function phaseOf(?StudioPlanImageAnalysis $analysis, CarbonImmutable $now): string
    {
        if ($analysis === null) {
            return 'none';
        }

        if ($analysis->status->isInProgress()) {
            return match (true) {
                $analysis->isStale($now) => 'stale',
                $analysis->status === StudioImageAnalysisStatus::Queued => 'queued',
                default => 'running',
            };
        }

        return $analysis->status === StudioImageAnalysisStatus::Failed ? 'failed' : 'completed';
    }

    /**
     * Whether the media can be written from: none, still being processed —
     * or just processed, its poster's analysis about to be asked for by the
     * media queue — failed, or ready.
     */
    private static function mediaOf(?MediaAsset $media, ?StudioPlanImageAnalysis $analysis, bool $configured, CarbonImmutable $now): string
    {
        return match (true) {
            $media === null => 'none',
            $media->status === MediaStatus::Processing => 'processing',
            $media->status === MediaStatus::Failed => 'failed',
            // As the analysis card waits for it (StudioPlanImageAnalysisCard).
            $analysis === null && $configured && $media->media_type !== MediaType::Image
                && $media->updated_at !== null && $media->updated_at->greaterThan($now->subMinutes(10)) => 'awaiting',
            default => 'ready',
        };
    }

    /** Whether the post and its thread can be written at all: both requests configured. */
    private function configured(): bool
    {
        return app(StudioPostWriter::class)->isConfigured() && app(StudioThreadWriter::class)->isConfigured();
    }

    /**
     * Generate post's request, waited for before the thread: the attempt on
     * screen replaced — or, while one is on its way, that one waited for.
     */
    private function writePost(StudioPlan $plan, bool $replaces): void
    {
        $asked = $this->request($plan);

        if ($asked === null) {
            return;
        }

        $analysis = $asked['analysis'];
        // Generate post's own chain from now on: whatever the post written again waited for is no longer its — nor
        // the attempt joined here, should the post written again have asked for it in an answer that never came.
        $this->endRewrite();
        Cache::forget(self::rewriteKey($this->planId, $this->pageKey, $analysis->attempt_id));
        $this->awaiting = $analysis->attempt_id;

        // The answer is for this attempt, and for the comments the question showed.
        if ($replaces && $this->askedAbout !== null) {
            session()->put(self::REPLACES_SESSION.'.'.$this->planId, ['attempt' => $analysis->attempt_id, 'discussion' => $this->askedAbout]);
        }
    }

    /**
     * Whether the thread of this attempt may replace the plan's comments
     * as they are now: Generate post asked, and was answered, for this
     * attempt, about this very discussion. Taken by this attempt alone — a
     * word given for another one stays that one's.
     */
    public static function replacingConfirmed(int $planId, string $attemptId, string $discussion): bool
    {
        $key = self::REPLACES_SESSION.'.'.$planId;
        $kept = session($key);

        if (! is_array($kept) || ! is_string($kept['attempt'] ?? null) || ! hash_equals($kept['attempt'], $attemptId)) {
            return false;
        }

        session()->forget($key);

        return is_string($kept['discussion'] ?? null) && hash_equals($kept['discussion'], $discussion);
    }

    /**
     * Asks for the post to be written from its media: the first time, again,
     * or in place of a failure — the analysis with it. One on its way is
     * returned as it is: no paid request is made twice. Whether the attempt
     * returned was queued by this very call (`queued`) or stood already.
     *
     * @return array{analysis: StudioPlanImageAnalysis, queued: bool}|null
     */
    private function request(StudioPlan $plan): ?array
    {
        $plan->loadMissing('imageAnalysis');
        $analysis = $plan->imageAnalysis;
        $replacing = $analysis !== null && $analysis->isFor($this->imageAssetId) && ! $analysis->isUnderway(CarbonImmutable::now())
            ? $analysis->attempt_id
            : null;

        try {
            return app(RequestStudioImageAnalysisAction::class)->queue($this->admin(), $plan, (int) $this->imageAssetId, $replacing);
        } catch (CannotManageStudioPlanException $exception) {
            $this->toast(match (true) {
                $exception->isGone() => 'This draft was deleted, so nothing was sent.',
                $exception->isNotDraft() => 'This plan is no longer a draft, so nothing was sent.',
                default => 'You can’t manage publication plans any more, so nothing was sent.',
            });
        } catch (CannotRequestStudioImageAnalysisException $exception) {
            $this->toast($exception->error === StudioImageAnalysisError::StaleImage
                ? 'The photo was changed meanwhile, so nothing was sent. Reload the draft to write the post for the media it has now.'
                : $exception->error->message());
        }

        return null;
    }

    /** The plan the card writes for: there, with the media the editor showed. */
    private function writablePlan(): ?StudioPlan
    {
        if ($this->planId === 0 || $this->imageAssetId === null) {
            return null;
        }

        $plan = StudioPlan::query()->with('imageAnalysis')->find($this->planId);

        if ($plan === null) {
            $this->toast('This draft was deleted, so nothing was sent.');
        }

        return $plan;
    }

    /**
     * Hands one text of a batch to the editor's draft — only from a batch
     * written for the photo and the analysis the plan has now.
     */
    private function use(string $field, mixed $generationId, mixed $index): void
    {
        $generation = $this->freshBatch($generationId);

        if ($generation === null) {
            return;
        }

        $texts = $field === 'title' ? $generation->titles : $generation->descriptions;
        $text = is_numeric($index) && is_array($texts) ? ($texts[(int) $index] ?? null) : null;

        if (is_string($text)) {
            $this->dispatch('use-studio-suggestion', field: $field, text: $text);
        }
    }

    /**
     * The batch an option was chosen from, while it is still one of the
     * photo and the analysis the plan has now, in the post's language, and no
     * other post is being written from the media; none — said — otherwise.
     */
    private function freshBatch(mixed $generationId): ?StudioPlanTextGeneration
    {
        $plan = $this->planId !== 0 ? StudioPlan::query()->with('imageAnalysis')->find($this->planId) : null;
        $context = $plan !== null ? StudioPostTextContext::of($plan->image_asset_id, $plan->imageAnalysis) : null;
        $generation = $plan !== null && is_numeric($generationId)
            ? StudioPlanTextGeneration::query()->where('studio_plan_id', $plan->id)->whereKey((int) $generationId)->first()
            : null;

        if ($plan === null || $context === null || ! $context->complete || $generation === null || $plan->image_asset_id !== $this->imageAssetId
            || $generation->status !== StudioPostTextGenerationStatus::Completed
            || ! $generation->isFor($context->imageAssetId, $context->analysisHash)) {
            $this->toast('These options were written for an earlier photo or analysis, so nothing was used.');

            return null;
        }

        // Kept aside while another post is written from the media: what lands may replace it.
        if ($plan->imageAnalysis?->isFor($plan->image_asset_id) === true && $plan->imageAnalysis->isUnderway(CarbonImmutable::now())) {
            $this->toast('A new post is being written from the media: choose an option once it is written.');

            return null;
        }

        // Shown no more since the post was given another language: never used for it.
        if (! $generation->writtenIn($plan->language)) {
            $this->toast('These options were written in '.StudioLanguage::name($generation->writtenLanguage()).', and the post is in '.StudioLanguage::name($plan->language).' now, so nothing was used.');

            return null;
        }

        return $generation;
    }

    private function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function toast(string $message): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: 'error');
    }
}
