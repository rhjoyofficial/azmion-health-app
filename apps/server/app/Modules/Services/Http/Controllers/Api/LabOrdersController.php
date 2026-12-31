<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\MyOrders;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Http\Requests\LabOrderRequest;
use App\Modules\Services\Http\Support\OrderPages;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OrderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Orders at labs for the app, with the Actions of the website. A medicine order has addresses of its own and is a 404 here. */
final class LabOrdersController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly MyOrders $orders, private readonly OrderPages $pages, private readonly ConsentStatus $own) {}

    public function store(LabOrderRequest $request, PlaceLabOrder $place): JsonResponse
    {
        $user = AccountPages::user($request);
        $order = $place->handle($user, $this->personId($request, $request->input('person_id')), $request->order());

        return $this->one($order->load('partner'), 201);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->query('filter');
        $personId = $this->personId($request, is_array($filters) ? ($filters['person_id'] ?? null) : null);
        $known = ListQuery::from($request)->filters(['person_id' => static fn (): null => null]);
        $page = $this->orders->page(AccountPages::user($request), $personId, $known, 'lab\_%');

        return new JsonResponse($page->through($this->row(...))->toArray(), headers: self::PRIVATE);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $opened = $this->lab($request, $order);

        return new JsonResponse(['data' => [...$this->row($opened), ...self::snake($this->more($opened))]], headers: self::PRIVATE);
    }

    public function cancel(Request $request, string $order, CancelOrder $cancel): JsonResponse
    {
        $this->lab($request, $order);

        return $this->one($cancel->handle(AccountPages::user($request), $order)->load('partner'));
    }

    private function lab(Request $request, string $orderId): ServiceOrder
    {
        $order = $this->orders->open(AccountPages::user($request), $orderId);

        return $order->kind === OrderAccess::MEDICINE ? throw new NotFoundHttpException : $order;
    }

    /** The one that is named, else the own person. Whether this login orders for them is asked by the Action. */
    private function personId(Request $request, mixed $named): string
    {
        return is_string($named) && $named !== '' ? $named : ($this->own->personId(AccountPages::user($request)) ?? throw new NotFoundHttpException);
    }

    private function one(ServiceOrder $order, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $this->row($order)], $status, self::PRIVATE);
    }

    /** @return array<string, mixed> */
    private function row(ServiceOrder $order): array
    {
        return self::snake($this->pages->facts($order));
    }

    /** @return array<string, mixed> without the words of a pharmacy, which no order of a lab has */
    private function more(ServiceOrder $order): array
    {
        $more = $this->pages->more($order);

        return [...$more, 'lines' => array_map(static fn (array $line): array => Arr::only($line, ['name', 'quantity', 'taka']), $more['lines'])];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function snake(array $values): array
    {
        return array_combine(array_map(Str::snake(...), array_keys($values)), $values);
    }
}
