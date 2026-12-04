<?php

namespace App\Http\Controllers\Gallery;

use App\Auth\HubSignIn;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\Labels;
use App\Domain\Gallery\Listings;
use App\Domain\Gallery\SearchParams;
use App\Http\Controllers\Controller;
use App\Support\Site;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The landing page and `/gallery`, from `app/page.tsx` and `app/gallery`. */
class GalleryController extends Controller
{
    public function home(Request $request): View
    {
        return view('gallery.home', [
            'notice' => $this->notice($request),
            'newest' => Listings::newest(),
            'featured' => Listings::featured(),
            'filters' => GalleryQuery::parseFilters([]),
            'origin' => Site::importOrigin(),
        ]);
    }

    /**
     * Sign in and account deletion send the browser here with what happened in
     * the query, so the home page says it. Null when there is nothing to say.
     *
     * @return array{error: bool, text: string}|null
     */
    private function notice(Request $request): ?array
    {
        if ($request->query('deleted') === '1') {
            return ['error' => false, 'text' => 'Your account has been deleted.'];
        }
        $provider = HubSignIn::provider($request->query('provider'));

        return match ($request->query('error')) {
            'sign_in_failed' => ['error' => true, 'text' => ($provider !== null ? 'Signing in with '.HubSignIn::PROVIDERS[$provider] : 'Signing in').' did not work. Try again, or sign in another way.'],
            'no_code' => ['error' => true, 'text' => 'Signing in was not finished. Try again.'],
            default => null,
        };
    }

    /**
     * The Next app served the bare gallery from the CDN and rewrote a request
     * carrying a filter to `/gallery/filtered`. Here one action reads the query
     * either way. Parsing is forgiving: a typo in a shared link shows the
     * unfiltered gallery rather than an error.
     */
    public function index(Request $request): View
    {
        $filters = GalleryQuery::parseFilters(SearchParams::fromRequest($request)->toRecord());
        $page = Listings::page($filters);
        $accounts = array_map(fn (string $id) => ['id' => $id, 'name' => Listings::accountName($id) ?? 'Unknown account'], $filters->account);

        // `/widgets` lands here filtered to widgets, so one kind names the page after itself.
        $heading = count($accounts) === 1 ? 'Gallery by '.$accounts[0]['name']
            : (count($filters->kind) === 1 ? Labels::kindPlural($filters->kind[0]) : 'Gallery');

        return view('gallery.index', [
            'title' => $heading,
            'heading' => $heading,
            'description' => Labels::kindsPlural().' shared by other players.',
            'filters' => $filters,
            'page' => $page,
            'facets' => Listings::facets(),
            'accounts' => $accounts,
            'lastPage' => max(1, (int) ceil($page['count'] / GalleryQuery::PAGE_SIZE)),
            'origin' => Site::importOrigin(),
        ]);
    }
}
