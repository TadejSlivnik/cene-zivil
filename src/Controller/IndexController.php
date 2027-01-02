<?php

namespace App\Controller;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use App\Entity\ProductSort;
use App\Entity\SearchTermCount;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

class IndexController extends AbstractController
{
    /** Characters a search needs, not counting spaces; a shorter one shows the deals list with a hint. */
    public const MIN_QUERY_LENGTH = 3;
    /** Old prices are offered when a search finds fewer current products than this, from at most this many stores. Estimates, not measured. */
    private const OFFER_OLD_BELOW_PRODUCTS = 10;
    private const OFFER_OLD_MAX_STORES = 2;
    private const MAX_TERMS = 10;
    private const MAX_TERM_LENGTH = 100;
    private const MAX_SESSION_TERMS = 200;

    public function __construct(
        #[Autowire(service: 'store_counts.cache')]
        private readonly CacheInterface $storeCountsCache,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET'], defaults: ['query' => ''])]
    public function index(Request $request, EntityManagerInterface $em, RequestStack $requestStack): Response
    {
        return $this->render('index.html.twig', [
            'title' => 'Cene živil',
            'metaTitle' => 'Cene živil v slovenskih trgovinah – primerjaj Mercator, Hofer, Lidl, Spar, Tuš, DM',
            'metaDescription' => 'Primerjaj aktualne cene živil v trgovinah Mercator, Hofer, Lidl, Spar, Tuš in DM. Preglej akcije, popuste, cene na enoto in hitro poišči želene izdelke.',
            'metaKeywords' => 'cene živil, primerjava cen, trgovine Slovenija, Mercator, Hofer, Lidl, Spar, Tuš, DM, akcije, popusti, prehrambeni izdelki, živila',
            'canonical' => 'https://www.cene-zivil.si',
        ] + $this->search($request, $em, $requestStack));
    }

    /**
     * The results fragment: takes the same query as `/` (shared search()) and renders index/results.html.twig,
     * which is `#results` plus a hidden `#result-counts` block with one `[data-count]` per key (`all`, each store,
     * `discounted`, `old`) and the raw number in `data-value`. `old`'s text is the small line of the
     * "Tudi starejše cene" switch: a hint instead of a count while the switch is disabled.
     * Sent with `X-Robots-Tag: noindex`.
     *
     * workspace.js and scanner.js parse it. workspace.js copies each count's text into the page verbatim,
     * so that text must be formatted exactly as index.html.twig formats it.
     */
    #[Route('/rezultati', name: 'results', methods: ['GET'])]
    public function results(Request $request, EntityManagerInterface $em, RequestStack $requestStack): Response
    {
        $response = $this->render('index/results.html.twig', $this->search($request, $em, $requestStack));
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * Reads the search request and returns the template variables shared by the page and the results fragment.
     *
     * @return array<string, mixed>
     */
    private function search(Request $request, EntityManagerInterface $em, RequestStack $requestStack): array
    {
        $query = $request->query->get('q', '');
        $discountedOnly = (bool) $request->query->get('d', '');
        // all() throws a 400 if "sources" is not an array; drop nested values
        $sources = array_values(array_filter($request->query->all('sources'), 'is_string'));
        // Unknown stores are dropped, the rest keep Product::SOURCES order; every store selected means no filter.
        $sources = array_values(array_intersect(array_keys(Product::SOURCES), $sources));
        if (count($sources) === count(Product::SOURCES)) {
            $sources = [];
        }

        $terms = explode(' ', $query);
        $terms = array_map('trim', $terms);
        $terms = array_map('mb_strtolower', $terms);
        $terms = array_unique($terms);
        // Each term adds two LIKE clauses and may be stored in SearchTermCount (varchar 255).
        $terms = array_slice(array_values(array_filter($terms, function ($term) {
            return '' !== $term && mb_strlen($term) <= self::MAX_TERM_LENGTH;
        })), 0, self::MAX_TERMS);

        $queryTooShort = false;
        if (mb_strlen(implode('', $terms)) < self::MIN_QUERY_LENGTH) {
            $queryTooShort = [] !== $terms;
            $terms = [];
            $discountedOnly = true;
        }

        // An old discount does not count as one, so "Samo znižani" leaves no old price to add.
        $withOld = [] !== $terms && !$discountedOnly && (bool) $request->query->get('o', '');

        $sort = ProductSort::tryFrom((string) $request->query->get('sort', '')) ?? ProductSort::defaultFor($discountedOnly);

        if ($terms) {
            if ($session = $requestStack->getSession()) {
                $previousTerms = $session->get('search_terms', []);
                // Keep only the most recent terms so a long-lived session can't grow without bound.
                $allTerms = array_slice(array_values(array_unique(array_merge($previousTerms, $terms))), -self::MAX_SESSION_TERMS);
                $session->set('search_terms', $allTerms);

                $searchTerms = array_diff($terms, $previousTerms);
                $searchTerms = array_filter($searchTerms, function ($term) {
                    return mb_strlen($term) > 2; // Only track terms longer than 2 characters
                });
                if ($searchTerms) {
                    $em->getRepository(SearchTermCount::class)->addSearchTerms($searchTerms);
                }
            }
        }

        $repo = $em->getRepository(Product::class);
        $products = $repo->findByTerms($terms, $discountedOnly, $sources, $sort, $withOld);

        // Without search terms every request gets the same counts: store_counts.cache keeps them for 5 minutes.
        $bySource = $terms
            ? $repo->countBySource($terms)
            : $this->storeCountsCache->get('no_terms', fn () => $repo->countBySource([]));
        $storeCounts = array_map(
            fn (array $c) => $discountedOnly ? $c['discounted'] : $c['total'] + ($withOld ? $c['old'] : 0),
            $bySource,
        );
        $allCount = array_sum($storeCounts);
        $scope = array_flip($sources ?: array_keys(Product::SOURCES));
        $matchCount = array_sum(array_intersect_key($storeCounts, $scope));
        $discountedCount = array_sum(array_column(array_intersect_key($bySource, $scope), 'discounted'));
        // Read only with search terms: cached counts without terms may lack this key.
        $oldCount = $terms ? array_sum(array_column(array_intersect_key($bySource, $scope), 'old')) : 0;
        $currentByStore = array_column(array_intersect_key($bySource, $scope), 'total');
        $currentCount = array_sum($currentByStore);
        $offerOld = [] !== $terms && !$discountedOnly && !$withOld
            && $currentCount < self::OFFER_OLD_BELOW_PRODUCTS
            && count(array_filter($currentByStore)) <= self::OFFER_OLD_MAX_STORES
            && $oldCount > $currentCount;
        $limited = $matchCount > ProductRepository::RESULT_LIMIT;
        $productIds = array_map(fn (Product $p) => $p->getId(), $products);
        $historyCounts = $repo->countPriceHistories($productIds);
        $partialIds = $repo->partialMatchIds($terms, $productIds);
        $filtersActive = [] !== $sources || ([] !== $terms && ($discountedOnly || $withOld));

        return [
            'products' => $products,
            'terms' => $terms,
            'query' => $query,
            'discountedOnly' => $discountedOnly,
            'sort' => $sort,
            'sources' => Product::SOURCES,
            'selectedSources' => $sources,
            'storeCounts' => $storeCounts,
            'allCount' => $allCount,
            'matchCount' => $matchCount,
            'discountedCount' => $discountedCount,
            'withOld' => $withOld,
            'oldCount' => $oldCount,
            'offerOld' => $offerOld,
            'limited' => $limited,
            'historyCounts' => $historyCounts,
            'partialIds' => $partialIds,
            'queryTooShort' => $queryTooShort,
            'filtersActive' => $filtersActive,
        ];
    }

    #[Route('/pravno-obvestilo', name: 'disclaimer', methods: ['GET'])]
    public function disclaimer()
    {
        return $this->render('disclaimer.html.twig', [
            'title' => 'Pravno obvestilo',
            'metaDescription' => 'Preberite, od kod pridobivamo cene in zakaj so le informativne. Pojasnjujemo tudi, katere podatke o iskanjih hranimo in čemu služi sejni piškotek.',
            'canonical' => 'https://www.cene-zivil.si/pravno-obvestilo',
        ]);
    }

    #[Route('/pogoji-uporabe', name: 'terms_of_use', methods: ['GET'])]
    public function termsOfUse()
    {
        return $this->render('termsOfUse.html.twig', [
            'title' => 'Pogoji uporabe',
            'metaDescription' => 'Preverite, kako smete uporabljati vsebine na spletnem mestu Cene živil, kdaj potrebujete pisno soglasje upravljavca in za kaj ta ne odgovarja.',
            'canonical' => 'https://www.cene-zivil.si/pogoji-uporabe',
        ]);
    }

    /**
     * Price history as JSON: `{title, store, price, unitPrice, unit, records: [{date (ISO 8601), price, unitPrice}]}`,
     * with every record, oldest first. Responds 404 `{error}` when the product does not exist or has no history.
     *
     * price-history.js computes the six-month range in the browser.
     */
    #[Route('/chart/{productId}', name: 'chart', requirements: ['productId' => '\d+'], methods: ['GET'])]
    public function chart($productId, EntityManagerInterface $em)
    {
        $product = $em->getRepository(Product::class)->find($productId);
        if (!$product instanceof Product) {
            return $this->json(['error' => 'Product not found.'], 404);
        }

        $productPrices = $em->getRepository(ProductPriceHistory::class)->findBy(['product' => $productId], ['createdAt' => 'ASC']);
        if (!$productPrices) {
            return $this->json(['error' => 'No price history found for this product.'], 404);
        }

        $records = [];
        foreach ($productPrices as $priceHistory) {
            $records[] = [
                'date' => $priceHistory->getCreatedAt()->format('c'),
                'price' => (float) $priceHistory->getPrice(),
                'unitPrice' => (float) $priceHistory->getUnitPrice(),
            ];
        }

        return $this->json([
            'title' => $product->getTitle(),
            'store' => $product->getTrgovina(),
            'price' => (float) $product->getPrice(),
            'unitPrice' => (float) $product->getUnitPrice(),
            'unit' => $product->getUnit(),
            'records' => $records,
        ]);
    }
}
