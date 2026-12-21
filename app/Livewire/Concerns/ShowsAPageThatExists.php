<?php

namespace App\Livewire\Concerns;

use App\Support\Seo\Canonical;
use App\Support\Seo\Indexing;
use Closure;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * For a component that uses WithPagination: a page past the last one — an old
 * link, or a list that shrank while it was open — shows the last page instead
 * of an empty list that reads as "nothing here". Such an address is no page
 * of its own: it names the page shown as its canonical and is left out of the
 * index, so `?page=99` is never a copy of it in search results
 * (Canonical::pageShown()).
 */
trait ShowsAPageThatExists
{
    /**
     * @template TValue
     *
     * @param  Closure(): LengthAwarePaginator<int, TValue>  $query
     * @return LengthAwarePaginator<int, TValue>
     */
    protected function pageThatExists(Closure $query): LengthAwarePaginator
    {
        $page = $query();

        if ($page->isEmpty() && $page->currentPage() > $page->lastPage()) {
            $this->setPage($page->lastPage(), $page->getPageName());
            Canonical::pageShown(request(), $page->lastPage());
            Indexing::leaveOut(request());

            $page = $query();
        }

        return $page;
    }
}
