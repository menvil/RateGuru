{{--
    A cell of the goal's column in Overview's sources (SourceGoals): a skeleton
    until its figures come, then how many reached the goal and their share.
    `$of` names the row: `of ` and a source, `rest` or `all`.
--}}
<div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-analytics__figure" role="cell" data-testid="source-goal">
    <template x-if="goals === null"><x-admin.ui.skeleton width="44px" height="14px" class="rg-admin-source-goals__skeleton" /></template>
    <span x-text="goals?.[@js($of)]?.reached ?? ''"></span>
    <span class="rg-admin-analytics__rate" x-text="goals?.[@js($of)]?.share ?? ''"></span>
</div>
