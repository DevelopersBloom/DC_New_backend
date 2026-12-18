<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRateRequest;
use App\Http\Requests\ChangeOwnPasswordRequest;
use App\Http\Requests\UpdateAdminRequest;
use App\Http\Resources\UserResource;
use App\Models\Category;
use App\Models\CategoryRate;
use App\Models\Contract;
use App\Models\ContractAmountHistory;
use App\Models\Deal;
use App\Models\DealAction;
use App\Models\Discount;
use App\Models\File;
use App\Models\LoanNdm;
use App\Models\LumpRate;
use App\Models\Order;
use App\Models\Pawnshop;
use App\Models\Payment;
use App\Models\PaymentEntry;
use App\Models\Prepayment;
use App\Models\Subcategory;
use App\Models\SubcategoryItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\DealUpdateService;
use App\Services\DealsTableOnlyUpdateService;
use App\Services\PostingDatePolicy;
use App\Services\FullPaymentDealReversalService;
use App\Services\RegularPaymentDealReversalService;
use App\Services\ReprovideDealReversalService;
use App\Exceptions\ReprovideReversalException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AdminControllerNew extends Controller
{
    /**
     * Get admin info
     * @return UserResource
     */
    public function get(): UserResource
    {
        $user = User::with('files')->findOrFail(auth()->id());

        return new UserResource($user);
    }

    /**
     * Update admin info
     * @param UpdateAdminRequest $request
     * @return JsonResponse
     */
    public function update(UpdateAdminRequest $request): JsonResponse
    {
        $user = User::findOrFail(auth()->id());
        $validated = $request->validated();
        $user->update($validated);

        return response()->json([
            'message' => 'User information updated successfully',
        ]);
    }

    /**
     * Let any authenticated user change their own password
     */
    public function changePassword(ChangeOwnPasswordRequest $request): JsonResponse
    {
        $user = User::findOrFail(auth()->id());
        $user->forceFill([
            'password'             => Hash::make($request->validated('password')),
            'must_change_password' => false,
        ])->save();

        // CU7: the change revokes every token of this user, the one in use included;
        // hand back a new one so this session can go on.
        $token = auth('api')->login($user);

        return response()->json([
            'message'      => 'Գաղտնաբառը փոխվեց։',
            'access_token' => $token,
            'token_type'   => 'bearer',
            'expires_in'   => auth('api')->factory()->getTTL() * 60,
        ]);
    }

    /**
     * Upload or update files for admin user
     * @param Request $request
     * @return JsonResponse
     */
    public function uploadFile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => 'nullable|file|mimes:jpg,png,pdf,docx',
            'file_type' => 'required|string|max:255',
            'file_id' => 'nullable|exists:files,id',
        ]);

        $file = null;

        if ($request->has('file_id')) {
            $file = File::findOrFail($validated['file_id']);
            // If a new file is uploaded, replace the old one
            if ($request->hasFile('file')) {
                Storage::delete('public/client/files/' . $file->name);

                $uploadedFile = $request->file('file');
                $fileName = time() . '_' . $uploadedFile->getClientOriginalName();
                $uploadedFile->move(storage_path('app/public/client/files'), $fileName);

                $file->name = $fileName;
                $file->type = $uploadedFile->getClientMimeType();
                $file->original_name = $uploadedFile->getClientOriginalName();
            }

            $file->file_type = $validated['file_type'];
            $file->save();
        } else {
            $uploadedFile = $request->file('file');
            $fileName = time() . '_' . $uploadedFile->getClientOriginalName();
            $uploadedFile->move(storage_path('app/public/client/files'), $fileName);

            $file = File::create([
                'name' => $fileName,
                'type' => $uploadedFile->getClientMimeType(),
                'original_name' => $uploadedFile->getClientOriginalName(),
                'file_type' => $validated['file_type'],
                'fileable_id' => auth()->id(),
                'fileable_type' => User::class,
            ]);
        }

        return response()->json([
            'message' => 'File processed successfully.',
            'file' => $file,
        ], 201);
    }
    public function downloadFile(int $id)
    {
        $file = File::findOrFail($id);

        if ($file->fileable_id !== auth()->id() || $file->fileable_type !== User::class) {
            return response()->json([
                'message' => 'Unauthorized to download this file.',
            ], 403);
        }

        $filePath = storage_path('app/public/client/files/' . $file->name);

        if (!file_exists($filePath)) {
            return response()->json([
                'message' => 'File not found.',
            ], 404);
        }
        $mimeType = mime_content_type($filePath);


        return response()->download($filePath, $file->original_name,[
            'Content-Type' => $mimeType,
        ]);
    }

    /**
     * Get categories with rates
     * @return JsonResponse
     */
    public function getCategories(): JsonResponse
    {
        $categories = Category::whereNull('deleted_at')
            ->select('id','name', 'title')
            ->with(['categoryRates' => function ($query) {
                $query->select('id','category_id', 'interest_rate', 'penalty', 'min_amount', 'max_amount');
            }])
            ->get();
        return response()->json([
            'categories' => $categories
        ]);
    }

    /**
     * Update or create category rates
     * @param CategoryRateRequest $request
     * @return JsonResponse
     */
    public function saveRates(CategoryRateRequest $request): JsonResponse
    {
        $validatedData = $request->validated();

        DB::beginTransaction();

        try {
            foreach ($validatedData['rates'] as $data) {
                $id = $data['id'];
                if ($id > 0) {
                    $categoryRate = CategoryRate::findOrFail($id);
                    $categoryRate->update([
                        'interest_rate' => $data['interest_rate'] ?? $categoryRate->interest_rate,
                        'penalty' => $data['penalty'] ?? $categoryRate->penalty,
                        'min_amount' => $data['min_amount'] ?? $categoryRate->min_amount,
                        'max_amount' => $data['max_amount'] ?? $categoryRate->max_amount,
                    ]);
                } else {
                    CategoryRate::create([
                        'category_id' => $data['category_id'],
                        'interest_rate' => $data['interest_rate'] ?? null,
                        'penalty' => $data['penalty'] ?? null,
                        'min_amount' => $data['min_amount'] ?? null,
                        'max_amount' => $data['max_amount'] ?? null,
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Category rates processed successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'An error occurred while processing category rates',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    public function deleteRate($id)
    {
        $categoryRate = CategoryRate::find($id);

        if (!$categoryRate) {
            return response()->json([
                'message' => 'Category rate not found.',
            ],404);
        }
        $categoryRate->delete();

        return response()->json([
            'message' => 'Category rates deleted successfully.',
        ]);
    }
    public function getLumpRates(): JsonResponse
    {
        $lump_rates = LumpRate::select('id','lump_rate','min_amount','max_amount')->get();
        return response()->json([
            'lump_rates' => $lump_rates
        ]);
    }

    public function createLumpRate(Request $request)
    {
        $validated = $request->validate([
            'lump_rate' => 'required|numeric',
            'min_amount' => 'nullable|integer|min:0',
            'max_amount' => 'nullable|integer|min:0',
        ]);

        LumpRate::create([
            'lump_rate'       => $validated['lump_rate'] ,
            'min_amount'    => $validated['min_amount'] ?? null,
            'max_amount'    => $validated['max_amount'] ?? null,
        ]);

        return response()->json([
            'message' => 'Lump rate created successfully!',
        ], 201);
    }


    public function getCategoryDuration(): JsonResponse
    {
        $category_duration = Category::select('id','name','title','duration')->get();

        return response()->json([
            'message' => 'Category durations retrieved successfully.',
            'category_duration' => $category_duration
        ]);
    }
    public function saveCategoryDuration(Request $request): JsonResponse
    {
        $validated_data = $request->validate([
            'durations' => 'required|array',
            'durations.*.category_id' => 'required|exists:categories,id',  // Category ID must exist
            'durations.*.duration' => 'required|integer|min:0',
        ]);
        foreach ($validated_data['durations'] as $duration) {
            $category = Category::find($duration['category_id']);

            if ($category) {
                $category->duration = $duration['duration'];
                $category->save();
            }
        }
        return response()->json([
            'message' => 'Durations for categories saved successfully.',
        ]);
    }

    public function updateLumpRate(Request $request,$id)
    {
        $validated = $request->validate([
            'lump_rate' => 'required|numeric',
            'min_amount' => 'nullable|integer|min:0',
            'max_amount' => 'nullable|integer|min:0',
        ]);

        $lumpRate = LumpRate::find($id);

        if (!$lumpRate) {
            return response()->json([
                'message' => 'Lump rate not found.',
            ], 404);
        }

        $lumpRate->lump_rate = $validated['lump_rate'];
        $lumpRate->min_amount = $validated['min_amount'] ?? $lumpRate->min_amount;
        $lumpRate->max_amount = $validated['max_amount'] ?? $lumpRate->max_amount;

        $lumpRate->save();

        return response()->json([
            'message' => 'Lump rate updated successfully!',
        ]);
    }

    public function deleteLumpRate($id)
    {
        $lumpRate = LumpRate::find($id);

        if (!$lumpRate) {
            return response()->json([
                'message' => 'Lump rate not found.',
            ], 404);
        }

        $lumpRate->delete();

        return response()->json([

            'message' => 'Lump rate deleted successfully.',
        ]);
    }

    public function getCategoriesWithSubcategories(): JsonResponse
    {
        $categories = Category::with('subcategories.items')->get();

        return response()->json([
            'categories' => $categories
        ]);
    }
    public function addSubcategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name'        => 'required|string|max:255',
        ]);

        $existing_subcategory = Subcategory::where('category_id',$validated['category_id'])
            ->where('name',$validated['name'])
            ->first();

        if ($existing_subcategory) {
            return response()->json([
                'message' => 'Subcategory already exists for this category.',
                'subcategory' => $existing_subcategory
            ], 409);
        }

        Subcategory::create($validated);

        return response()->json([
            'message' => 'Subcategory added successfully.',
        ], 201);
    }
    public function addSubcategoryItem(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subcategory_id' => 'required|exists:subcategories,id',
            'model' => 'required|string|max:255',
        ]);

        $existingItem = SubcategoryItem::where('subcategory_id', $validated['subcategory_id'])
            ->where('model', $validated['model'])
            ->first();

        if ($existingItem) {
            return response()->json([
                'message' => 'Subcategory item already exists for this subcategory.',
            ], 409);
        }

        $subcategoryItem = SubcategoryItem::create($validated);

        return response()->json([
            'message' => 'Subcategory item added successfully.',
            'subcategory_item' => $subcategoryItem,
        ], 201);
    }

    public function deleteSubcategoryItem(int $id): JsonResponse
    {
        $subcategory_item = SubcategoryItem::find($id);
        if (!$subcategory_item) {
            return response()->json([
                'message' => 'Item not found.'
            ], 404);
        }

        $subcategory_item->delete();

        return response()->json([
            'message' => 'Item deleted successfully.'
        ]);
    }

    public function getPawnshops(): JsonResponse
    {
        $pawnshops = Pawnshop::select(['id', 'city', 'license', 'assurance_money'])
            ->withCount('users')
            ->with(['users:id,name,surname,middle_name,role,pawnshop_id'])
            ->get()
            ->map(function ($pawnshop) {
                $enter = $pawnshop->deals()->where('type', 'in')->where('filter_type',Deal::NDM_DEAL)->sum('amount') ?? 0;
                $exist = $pawnshop->deals()->where('type', 'cost_out')->where('filter_type',Deal::NDM_DEAL)->sum('amount') ?? 0;
                $pawnshop->ndm = $enter - $exist;
                return $pawnshop;
            });

        return response()->json([
            "pawnshops" => $pawnshops,
        ]);
    }
    public function updatePawnshop(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'city' => 'required|string|max:255',
            'license' => 'required|string|max:255',
            'assurance_money' => 'nullable|numeric|min:0',
        ]);

        $pawnshop = Pawnshop::withTrashed()->find($id);

        if (!$pawnshop) {
            return response()->json([
                'message' => 'Pawnshop not found',
            ], 404);
        }

        $pawnshop->city = $validated['city'];
        $pawnshop->license = $validated['license'];
        if (isset($validated['assurance_money'])) {
            $pawnshop->assurance = $validated['assurance_money'];
        }

        $pawnshop->save();

        return response()->json([
            'message' => 'Pawnshop updated successfully',
            'pawnshop' => $pawnshop
        ]);
    }
    public function updatePawnshops(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pawnshops' => 'required|array',
            'pawnshops.*.id' => 'required|exists:pawnshops,id',
            'pawnshops.*.city' => 'required|string|max:255',
            'pawnshops.*.license' => 'required|string|max:255',
            'pawnshops.*.assurance_money' => 'nullable|numeric|min:0',
        ]);

        $updatedPawnshops = [];
        foreach ($validated['pawnshops'] as $pawnshopData) {
            $pawnshop = Pawnshop::withTrashed()->find($pawnshopData['id']);
            if ($pawnshop) {
                $pawnshop->city = $pawnshopData['city'];
                $pawnshop->license = $pawnshopData['license'];
                if (isset($pawnshopData['assurance_money'])) {
                    $pawnshop->assurance_money = $pawnshopData['assurance_money'];
                }
                $pawnshop->save();
            }
        }

        return response()->json([
            'message' => 'Pawnshops updated successfully',
        ]);
    }
    public function getDeals(Request $request): JsonResponse
    {
        $filter_type = $request->query('filter', 'history');
        $perPage = $request->query('per_page', 15);

        $dealsQuery = Deal::select(
            'id',
            DB::raw("DATE(date) as date"),
            'amount',
            'type',
            'receiver',
            'client_id',
            'order_id',
            'cash',
            'contract_id',
            'payment_id',
            'filter_type',
            'delay_days',
            'interest_amount',
            'purpose',
            'penalty',
            'discount',
            'created_by',
            'principal_amount',
            'prepayment_principal',
            'prepayment_interest',
        )
            ->with('client:id,name,surname')
            ->with('contract:id,mother,num')
            ->with('createdBy:id,name,surname');

        switch ($filter_type) {
            case 'cost_in':
                $dealsQuery->where('type', 'in');
                break;

            case 'cost_out':
                $dealsQuery->whereIn('type', ['cost_out', 'out']);
                break;

            case 'expense':
                $dealsQuery->where('type', 'cost_out')->where('filter_type', Order::EXPENSE_FILTER);
                break;

            case 'history':
            default:
                break;
        }

        $dealsQuery->orderBy('date', 'desc')->orderBy('id', 'desc');

        $deals = $dealsQuery->paginate($perPage);

        $paymentPurposes = ['Ամբողջական վճարում', 'Հերթական վճարում', 'Մասնակի վճարում'];
        $deals->getCollection()->transform(function ($deal) use ($paymentPurposes) {
            if ($deal->principal_amount === null && in_array($deal->purpose, $paymentPurposes, true)) {
                $deal->principal_amount = $deal->amount - ($deal->interest_amount ?? 0) - ($deal->penalty ?? 0);
            }

            return $deal;
        });

        return response()->json([
            'deals' => $deals
        ]);
    }
    public function getDeals1(Request $request): JsonResponse
    {
        $filterType = $request->query('filter', 'history');
        $perPage = $request->query('per_page', 20);

        $dealsQuery = Deal::query()
            ->select(
                'id',
                DB::raw("DATE(date) as date"),
                'amount',
                'type',
                'receiver',
                'client_id',
                'order_id',
                'cash',
                'contract_id',
                'delay_days',
                'interest_amount',
                'purpose',
                'penalty',
                'discount',
                'created_by'
            )
            ->with([
                'client:id,name,surname',
                'contract:id,mother,num',
                'createdBy:id,name,surname'
            ]);

        // Apply filters
        match ($filterType) {
            'cost_in'   => $dealsQuery->where('type', 'in'),
            'cost_out'  => $dealsQuery->whereIn('type', ['cost_out', 'out']),
            'expense'   => $dealsQuery->where('type', 'cost_out')->where('filter_type', Order::EXPENSE_FILTER),
            default     => null,
        };

        $dealsQuery->orderByDesc('date')->orderByDesc('id');

        $paginatedDeals = $dealsQuery->paginate($perPage);

        // Group by same date and same contract
        $groupedDeals = collect($paginatedDeals->items())
            ->groupBy(fn($deal) => $deal->date . '-' . $deal->contract_id)
            ->map(fn($group) => [
                'date'        => $group->first()->date,
                'contract_id' => $group->first()->contract_id,
                'contract'    => $group->first()->contract,
                'deals'       => $group->values()
            ])
            ->values();

        return response()->json([
            'deals' => $groupedDeals,
            'pagination' => [
                'current_page' => $paginatedDeals->currentPage(),
                'last_page'    => $paginatedDeals->lastPage(),
                'per_page'     => $paginatedDeals->perPage(),
                'total'        => $paginatedDeals->total(),
            ],
        ]);
    }


    /** DE-3: fields of a payment deal the Deals page may not change (see updateDeals()). */
    private const PAYMENT_DEAL_LOCKED_FIELDS = [
        'amount', 'interest_amount', 'penalty', 'principal_amount',
        'prepayment_principal', 'prepayment_interest', 'cash',
    ];

    public function updateDeals(
        Request $request,
        DealsTableOnlyUpdateService $dealsTableOnlyUpdate,
        DealUpdateService $dealUpdateService,
        PostingDatePolicy $postingDatePolicy
    ): JsonResponse {
        $validated = $request->validate([
            'deals' => 'required|array',
            'deals.*.id' => 'required|exists:deals,id',
            'deals.*.date' => 'required|date_format:Y-m-d',
            'deals.*.amount' => 'nullable|numeric|min:0',
            'deals.*.interest_amount' => 'nullable|numeric|min:0',
            'deals.*.penalty' => 'nullable|numeric|min:0',
            'deals.*.principal_amount' => 'nullable|numeric|min:0',
            'deals.*.prepayment_principal' => 'nullable|numeric|min:0',
            'deals.*.prepayment_interest' => 'nullable|numeric|min:0',
            'deals.*.cash' => 'nullable|boolean',
            'scopes' => 'sometimes|array',
            'scopes.pawnshop' => 'sometimes|boolean',
            'scopes.order_history' => 'sometimes|boolean',
            'scopes.order' => 'sometimes|boolean',
            'scopes.history' => 'sometimes|boolean',
            'scopes.contract' => 'sometimes|boolean',
            'scopes.payments' => 'sometimes|boolean',
            'scopes.documents_journal' => 'sometimes|boolean',
            'scopes.transactions' => 'sometimes|boolean',
            'scopes.accounting' => 'sometimes|boolean',
            'scopes.deal_actions' => 'sometimes|boolean',
        ]);

        $dealsById = \App\Models\Deal::whereIn('id', array_column($validated['deals'], 'id'))->get()->keyBy('id');
        foreach ($dealsById as $dealToEdit) {
            if ($blocked = $this->scheduleRegeneratedAfter($dealToEdit)) {
                return $blocked;
            }
        }

        // Explicit scopes (API callers) keep their old meaning.
        if (array_key_exists('scopes', $validated)) {
            return $this->updateDealsWithScopes($validated, $dealsTableOnlyUpdate, $dealUpdateService);
        }

        // Deals page: a payment's own row is edited alone, as before (its date drives
        // schedules and interest), and its order follows it. Every other deal
        // (expense, top-up, NDM, disbursement…) carries its order, history, journal and
        // transactions along, and its new date follows the payment-date rules.
        foreach ($validated['deals'] as $i => $dealData) {
            $deal = $dealsById[$dealData['id']];
            if (DealUpdateService::isPaymentDeal($deal)) {
                // DE-3: only the deals row and its order would change, while the payment
                // entries, journal, transactions and cash box stay on the posted amounts
                // (and a later delete reverses the edited amount). Money and cash flag of a
                // payment are therefore read-only here; correct a payment by deleting it
                // and paying again. Fields sent unchanged (or null) are accepted.
                foreach (self::PAYMENT_DEAL_LOCKED_FIELDS as $field) {
                    if (!array_key_exists($field, $dealData)) {
                        continue;
                    }
                    if ($dealData[$field] === null) {
                        unset($validated['deals'][$i][$field]); // was written as 0
                        continue;
                    }
                    $changed = $field === 'cash'
                        ? (bool) $dealData[$field] !== (bool) $deal->cash
                        : abs((float) $dealData[$field] - (float) ($deal->{$field} ?? 0)) >= 0.005;
                    if ($changed) {
                        return response()->json([
                            'success'    => false,
                            'error_code' => 'PAYMENT_DEAL_AMOUNT_LOCKED',
                            'message'    => 'Վճարման գործարքի գումարները և վճարման եղանակը հնարավոր չէ խմբագրել։ Ջնջեք վճարումը և կատարեք նորից։',
                            'deal_id'    => (int) $deal->id,
                            'field'      => $field,
                        ], 422);
                    }
                }
                if ($blocked = $this->paymentDealDateRefusal($deal, $dealData['date'], $postingDatePolicy)) {
                    return $blocked;
                }
                continue;
            }
            if (substr((string) $deal->date, 0, 10) !== $dealData['date']
                && ($blocked = $postingDatePolicy->validatePaymentDate($dealData['date']))) {
                return $blocked;
            }
        }

        $synced = [];
        $orderLeftAlone = [];
        DB::transaction(function () use ($validated, $dealsById, $dealsTableOnlyUpdate, $dealUpdateService, &$synced, &$orderLeftAlone) {
            foreach ($validated['deals'] as $dealData) {
                $deal = $dealsById[$dealData['id']];
                if (DealUpdateService::isPaymentDeal($deal)) {
                    // The payment itself stays a deals-table edit; its order follows it.
                    $oldAmount = (float) ($deal->amount ?? 0);
                    $oldDate = substr((string) $deal->date, 0, 10);
                    $dealsTableOnlyUpdate->updateOne($dealData);
                    if (!$dealUpdateService->syncPaymentDealOrder($deal->fresh(), $oldAmount)) {
                        $orderLeftAlone[] = (int) $deal->id;
                    }
                    // DE-4: journal, transactions, entries and history follow the new date.
                    if ($oldDate !== $dealData['date']) {
                        $dealUpdateService->movePaymentDealDate($deal->fresh(), $dealData['date']);
                    }
                    continue;
                }
                if (!$dealUpdateService->updateOne($dealData, DealUpdateService::NON_PAYMENT_SCOPES)) {
                    $orderLeftAlone[] = (int) $dealData['id'];
                }
                $synced[] = (int) $dealData['id'];
            }
        });

        return response()->json([
            'message' => 'Deals updated successfully',
            'mode' => 'by_deal_type',
            'synced_deal_ids' => $synced,
            'scopes_applied' => array_keys(DealUpdateService::NON_PAYMENT_SCOPES),
            // Deals whose order other deals share too: the order was not changed.
            'order_not_synced_deal_ids' => $orderLeftAlone,
        ]);
    }

    /**
     * DE-4: a payment deal's new date follows the payment-date rules (not in the
     * future, not in a closed period, not moved out of one), is not before the
     * contract was opened, and does not change its order among the contract's other
     * payments (each payment's interest and penalty were counted from the one before).
     */
    private function paymentDealDateRefusal(Deal $deal, string $newDate, PostingDatePolicy $postingDatePolicy): ?JsonResponse
    {
        $oldDate = substr((string) $deal->date, 0, 10);
        if ($oldDate === $newDate) {
            return null;
        }

        if ($blocked = $postingDatePolicy->validatePaymentDate($newDate)) {
            return $blocked;
        }
        if (\App\Models\AccountingPeriod::isClosed($oldDate)) {
            return response()->json([
                'success'    => false,
                'error_code' => 'PERIOD_CLOSED',
                'message'    => 'The accounting period of this payment is closed.',
            ], 422);
        }

        $contract = $deal->contract_id ? Contract::find($deal->contract_id) : null;
        if (!$contract) {
            return null;
        }

        $contractDate = substr((string) ($contract->date ?? ''), 0, 10);
        if ($contractDate !== '' && $newDate < $contractDate) {
            return response()->json([
                'success'    => false,
                'error_code' => 'DATE_BEFORE_CONTRACT',
                'message'    => "Վճարման ամսաթիվը չի կարող լինել պայմանագրի ամսաթվից ({$contractDate}) առաջ։",
            ], 422);
        }

        [$from, $to] = $oldDate < $newDate ? [$oldDate, $newDate] : [$newDate, $oldDate];
        $crossed = Deal::where('contract_id', $contract->id)
            ->where('id', '!=', $deal->id)
            ->whereIn('filter_type', ['payment', 'partial_payment', 'full_payment'])
            ->whereRaw('DATE(date) > ? AND DATE(date) < ?', [$from, $to])
            ->exists();
        if ($crossed) {
            return response()->json([
                'success'    => false,
                'error_code' => 'PAYMENT_ORDER_CHANGED',
                'message'    => 'Վճարումը չի կարող տեղափոխվել պայմանագրի մեկ այլ վճարումից այն կողմ։',
            ], 422);
        }

        return null;
    }

    private function updateDealsWithScopes(
        array $validated,
        DealsTableOnlyUpdateService $dealsTableOnlyUpdate,
        DealUpdateService $dealUpdateService
    ): JsonResponse {
        $scopes = $validated['scopes'] ?? [];
        $useScoped = $dealUpdateService->hasAnyScope($scopes);

        if ($useScoped) {
            $dealUpdateService->updateMany($validated['deals'], $scopes);

            return response()->json([
                'message' => 'Deals updated successfully',
                'mode' => 'scoped_sync',
                'scopes_applied' => array_keys(array_filter($scopes)),
            ]);
        }

        $dealsTableOnlyUpdate->updateMany($validated['deals']);

        return response()->json([
            'message' => 'Deals updated successfully',
            'mode' => 'deals_table_only',
            'tables_updated' => ['deals'],
        ]);
    }
    /**
     * A deal older than an active schedule regeneration must not be reversed or
     * edited: the rows its history points at were replaced by the regeneration.
     */
    private function scheduleRegeneratedAfter(Deal $deal): ?\Illuminate\Http\JsonResponse
    {
        if (!$deal->contract_id
            || !in_array($deal->filter_type, ['full_payment', 'payment', 'partial_payment'], true)) {
            return null;
        }

        if (\App\Services\Schedule\ScheduleRegenerator::activeSince($deal->contract_id, $deal->created_at)) {
            return response()->json([
                'success'    => false,
                'error_code' => 'SCHEDULE_REGENERATED',
                'message'    => 'The schedule was regenerated after this deal. Revert the schedule regeneration first.',
            ], 422);
        }

        return null;
    }

    public function deleteDeal($id, FullPaymentDealReversalService $fullPaymentDealReversalService, RegularPaymentDealReversalService $regularPaymentDealReversalService, ReprovideDealReversalService $reprovideDealReversalService)
    {
        $deal = Deal::find($id);
        if (!$deal) {
            return response()->json(['message' => 'Deal not found'], 404);
        }

        if ($blocked = $this->scheduleRegeneratedAfter($deal)) {
            return $blocked;
        }

        if ($blocked = $this->reprovideFeeDealRefusal($deal)) {
            return $blocked;
        }

        try {
            return DB::transaction(function () use ($deal, $fullPaymentDealReversalService, $regularPaymentDealReversalService, $reprovideDealReversalService) {
                if (ReprovideDealReversalService::isReprovideDeal($deal)) {
                    $diff = $reprovideDealReversalService->reverse($deal);

                    return response()->json([
                        'message'  => 'Re-provide deal reverted successfully',
                        'diff'     => $diff['sections'],
                        'warnings' => $diff['warnings'],
                    ], 200);
                }

                if ($deal->filter_type === 'full_payment') {
                    return $this->handleFullPaymentDeal($deal, $fullPaymentDealReversalService);
                }

                if ($deal->filter_type === 'payment') {
                    return $this->handleRegularPaymentDeal($deal, $regularPaymentDealReversalService);
                }

                if ($deal->filter_type === 'partial_payment') {
                    return $this->handlePartialPaymentDeal($deal, $fullPaymentDealReversalService);
                }

                // DE-8: a disbursement (and its one-time fee) is reversed, not just hidden.
                if ($deal->filter_type === 'contract') {
                    $result = app(\App\Services\DisbursementDealReversalService::class)->reverse($deal);
                    if ($result['refused']) {
                        // Refused before anything was written.
                        return response()->json($result['refused'], 422);
                    }

                    return response()->json([
                        'message' => 'Disbursement reverted successfully',
                        'summary' => $result['summary'],
                    ], 200);
                }

                $deal->delete();

                return response()->json(['message' => 'Deal deleted successfully']);
            });
        } catch (ReprovideReversalException $e) {
            return response()->json([
                'success'    => false,
                'error_code' => $e->errorCode,
                'message'    => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error while deleting data',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    private function reprovideFeeDealRefusal(Deal $deal): ?\Illuminate\Http\JsonResponse
    {
        $reprovideDeal = ReprovideDealReversalService::reprovideDealOwningFeeDeal($deal);
        if (!$reprovideDeal) {
            return null;
        }

        return response()->json([
            'success'           => false,
            'error_code'        => 'REPROVIDE_FEE_DEAL',
            'message'           => "This is the one-time fee of a re-provide. Delete the re-provide deal #{$reprovideDeal->id} instead; its fee is reversed with it.",
            'reprovide_deal_id' => $reprovideDeal->id,
        ], 422);
    }

    /**
     * Dry-run of handleFullPaymentDeal()/handleRegularPaymentDeal()'s reversal:
     * runs the exact same reversal-service call inside a transaction that gets
     * rolled back instead of committed, so the returned diff is guaranteed to
     * match what a real delete would do.
     */
    public function previewDeleteDeal($id, FullPaymentDealReversalService $fullPaymentDealReversalService, RegularPaymentDealReversalService $regularPaymentDealReversalService, ReprovideDealReversalService $reprovideDealReversalService)
    {
        $deal = Deal::find($id);
        if (!$deal) {
            return response()->json(['message' => 'Deal not found'], 404);
        }

        if ($blocked = $this->scheduleRegeneratedAfter($deal)) {
            return $blocked;
        }

        if ($blocked = $this->reprovideFeeDealRefusal($deal)) {
            return $blocked;
        }

        if (ReprovideDealReversalService::isReprovideDeal($deal)) {
            DB::beginTransaction();
            try {
                $diff = $reprovideDealReversalService->reverse($deal);
            } catch (ReprovideReversalException $e) {
                DB::rollBack();
                return response()->json([
                    'success'    => false,
                    'error_code' => $e->errorCode,
                    'message'    => $e->getMessage(),
                    'sections'   => [],
                    'warnings'   => [],
                ], 422);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Error while building deletion preview',
                    'error'   => $e->getMessage(),
                ], 500);
            }
            DB::rollBack();

            return response()->json($diff);
        }

        if (!in_array($deal->filter_type, ['full_payment', 'payment'], true)) {
            return response()->json([
                'message'  => 'Preview not supported for this deal type',
                'sections' => [],
                'warnings' => [],
            ]);
        }

        if ($deal->filter_type === 'payment' && $this->regularPaymentHasLaterDeal($deal)) {
            return response()->json([
                'message'  => 'Cannot delete this deal — a later payment exists on this contract.',
                'sections' => [],
                'warnings' => [],
            ], 422);
        }

        DB::beginTransaction();
        try {
            $diff = $deal->filter_type === 'full_payment'
                ? $fullPaymentDealReversalService->reverse($deal)
                : $regularPaymentDealReversalService->reverse($deal);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error while building deletion preview',
                'error'   => $e->getMessage(),
            ], 500);
        }
        DB::rollBack();

        return response()->json($diff);
    }

    /**
     * True when a later payment/partial_payment/full_payment deal exists on the
     * same contract, which blocks deleting $deal out of order. Shared between
     * the real delete and the preview so both agree on whether a delete is even
     * possible before either one touches the database.
     */
    private function regularPaymentHasLaterDeal(Deal $deal): bool
    {
        return Deal::where('contract_id', $deal->contract_id)
            ->where('id', '!=', $deal->id)
            ->whereIn('filter_type', ['payment', 'partial_payment', 'full_payment'])
            ->where(function ($q) use ($deal) {
                $q->where('date', '>', $deal->date)
                    ->orWhere(function ($q2) use ($deal) {
                        $q2->where('date', $deal->date)->where('id', '>', $deal->id);
                    });
            })
            ->exists();
    }

    private function handleRegularPaymentDeal(Deal $deal, RegularPaymentDealReversalService $regularPaymentDealReversalService)
    {
        if ($this->regularPaymentHasLaterDeal($deal)) {
            return response()->json([
                'message' => 'Cannot delete this deal — a later payment exists on this contract.',
            ], 422);
        }

        $diff = $regularPaymentDealReversalService->reverse($deal);

        return response()->json([
            'message'               => 'Payment deal reverted successfully',
            'diff'                  => $diff['sections'],
            'warnings'              => $diff['warnings'],
            'skipped_modifications' => $diff['skipped_modifications'],
        ], 200);
    }

    private function handleFullPaymentDeal(Deal $deal, FullPaymentDealReversalService $fullPaymentDealReversalService)
    {
        $diff = $fullPaymentDealReversalService->reverse($deal);

        return response()->json([
            'message'  => 'Full payment deal fully reverted successfully',
            'diff'     => $diff['sections'],
            'warnings' => $diff['warnings'],
        ], 200);
    }

    private function handlePartialPaymentDeal(Deal $deal, FullPaymentDealReversalService $fullPaymentDealReversalService)
    {
        $dealActions = DealAction::where('deal_id', $deal->id)->orderByDesc('id')->get();

        if ($dealActions->isEmpty()) {
            return response()->json(['message' => 'You cannot delete this deal.'], 403);
        }

        // DE-6: a recount partial points at the schedule row it created (deals.payment_id),
        // so the forceDelete of the new rows below failed on deals_payment_id_foreign (500).
        // Same as FullPaymentDealReversalService: drop the link first; the deal goes below.
        if ($deal->is_recount && $deal->payment_id) {
            $deal->update(['payment_id' => null]);
        }

        foreach ($dealActions as $dealAction) {
            $history = $dealAction->history;
            if ($deal->is_recount && isset($history['deleted_payment_ids'])) {
                Payment::where('contract_id', $deal->contract_id)
                    ->where('status', 'initial')
                    ->where('created_at', '>=', $deal->created_at)
                    ->forceDelete();

                Payment::whereIn('id', $history['deleted_payment_ids'])->restore();
            }
            $this->restoreHistory($dealAction->history);
            if (in_array($dealAction->type, ['partial', 'penalty']) && $dealAction->actionable) {
                if (!($dealAction->actionable instanceof \App\Models\Contract)) {
                    $dealAction->actionable->delete();
                }            }

            $dealAction->delete();

        }

        // DE-7: last, so the open rows end up exactly as before the payment (the
        // per-row history above holds 2-decimal values; rows are stored to 10 places).
        // Partials paid before the snapshot existed have none and keep the restore above.
        $snapshot = $dealActions->firstWhere('type', DealAction::SCHEDULE_SNAPSHOT);
        foreach (($snapshot->history['rows'] ?? []) as $row) {
            Payment::where('id', (int) $row['id'])->update(array_intersect_key(
                $row,
                array_flip(DealAction::SCHEDULE_SNAPSHOT_COLUMNS)
            ));
        }

        ContractAmountHistory::where('deal_id', $deal->id)->delete();

        // C10-2: the rest of what the regular-payment reversal undoes. The entries
        // (penalty_payment, partial_payment) would otherwise still count as paid, e.g.
        // in countPenalty(); the money would stay in the cashbox; and the registry
        // modifications would report a payment that no longer exists.
        PaymentEntry::where('deal_id', $deal->id)->delete();
        $this->reverseDealCashbox($deal);

        $warnings = [];
        $contract = Contract::find($deal->contract_id);
        if ($contract) {
            $result = $fullPaymentDealReversalService->deleteModificationsForContract(
                $contract,
                (string) $deal->date,
                ['PrincipalAmount', 'AmountsPaid']
            );
            foreach ($result['skipped'] as $skipped) {
                $warnings[] = "Modification ({$skipped['field_code']}) not deleted: {$skipped['reason']}.";
            }
        }

        $deal->delete();
        return response()->json(['message' => 'Deal deleted successfully', 'warnings' => $warnings], 200);
    }

    /** Takes an in-deal's money back out of the cashbox it went into (as RegularPaymentDealReversalService). */
    private function reverseDealCashbox(Deal $deal): void
    {
        if (!$deal->pawnshop_id || (float) $deal->amount <= 0) {
            return;
        }

        $pawnshop = Pawnshop::find($deal->pawnshop_id);
        if (!$pawnshop) {
            return;
        }

        $column = $deal->cash ? 'cashbox' : 'bank_cashbox';
        $pawnshop->{$column} = (float) ($pawnshop->{$column} ?? 0) + (float) $deal->amount * ($deal->type === 'in' ? -1 : 1);
        $pawnshop->save();
    }

    private function restoreHistory($history)
    {
        if (!$history)  return;
        foreach ($history as $key => $historyItem) {
            match ($key) {
            'payment_changes' => collect($historyItem)->each(fn($item) =>
                Payment::where('id', $item['payment_id'])
                    ->update([
                        'amount' => $item['old_amount'],
                        'paid' => $item['old_paid'],
                        'date' => $item['old_date'],
                        'principal_payment' => $item['old_principal'],
                        'interest_payment' => $item['old_interest'],
                        'status' => 'initial',
//                        'mother' => $item['old_mother'] ?? 0
                    ])
                ),
                // DE-6: left / provided_amount come back when the deal's PAY_MOTHER_AMOUNT
                // journal row is cascade-deleted (DocumentJournal::syncContractProvidedAmount-
                // OnMotherPaymentDelete), as in RegularPaymentDealReversalService. Restoring
                // them here too counted the principal twice after a recount partial
                // (100,000 → 86,725 → 113,275); the plain partial only came out right because
                // its history holds the already reduced values.
                'contract_changes' => Contract::where('id', $historyItem['contract_id'])
                    ->update([
                        'collected' => $historyItem['old_collected'],
                        'status' => 'initial',
                        'closed_at' => null,
                    ]),
                'mother_amount' => Payment::where('id', $historyItem['payment_id'])
                    ->update([
                        'mother' => $historyItem['old_mother'],
                        'status' => 'initial'
                    ]),
                default => null
            };
        }
    }
    public function deleteDiscount($id)
    {
        $discount = Discount::where('id', $id)->firstOrFail();

        // A pending or rejected discount (B11: all wait for approval) changed nothing.
        $history = json_decode($discount->history ?? '[]', true) ?: [];
        DB::beginTransaction();
        try {
            foreach ($history as $item) {
                switch ($item['type']) {
                    case 'penalty':
                        // Discounts made before B11 also wrote a payment entry for it,
                        // as if the money had been received.
                        PaymentEntry::where('payment_id', $item['payment_id'])->delete();
                        Payment::where('id', $item['payment_id'])->delete();
                        break;

                    case 'mother':
                        $payment = Payment::find($item['payment_id']);
                        $contract = Contract::find($item['contract_id']);

                        if ($payment && $contract) {
                            $payment->increment('mother', $item['amount']);
                            $newDiscount = max(($payment->discount_amount ?? 0) - $item['amount'], 0);
                            $payment->discount_amount = $newDiscount;
                            $payment->save();
                            $contract->decrement('collected', $item['amount']);
                            $contract->increment('left', $item['amount']);
                        }
                        break;

                    case 'regular_payment':
                        $payment = Payment::find($item['payment_id']);
                        if ($payment) {
                            $payment->decrement('paid', $item['amount']);
                            $payment->increment('amount', $item['amount']);
                            $newDiscount = max(($payment->discount_amount ?? 0) - $item['amount'], 0);
                            $payment->discount_amount = $newDiscount;
                            $payment->save();
                        }
                        break;

                    case 'status':
                        $payment = Payment::find($item['payment_id']);
                        if ($payment) {
                            $payment->update(['status' => $item['previous_status'] ?? 'initial']);
                        }
                        break;
                }
            }

            $discount->delete();
            DB::commit();
            return response()->json([
                'message' => 'Discount deleted successfully.'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function getDiscounts()
    {
        $discounts = Discount::selectRaw("id, contract_id, amount, DATE_FORMAT(created_at, '%d-%m-%Y') as date")
            ->with('contract:id,num')
            ->where('pawnshop_id', auth()->user()->pawnshop_id)
            ->orderBy('id', 'desc')
            ->get();
        return response()->json([
            'discounts' => $discounts
        ]);
    }

    // TEMP: debug endpoint for checking ClientClassificationService::maxOverdueDaysForClient — remove after verification
    public function debugClientOverdue(int $id): JsonResponse
    {
        $service = app(\App\Services\ClientClassificationService::class);
        $client = \App\Models\Client::with('classification')->findOrFail($id);

        $maxOverdueDays = $service->maxOverdueDaysForClient($client);
        $today = Carbon::now('Asia/Yerevan')->startOfDay();

        $contracts = $client->contracts()
            ->where('status', 'initial')
            ->provided()
            ->with(['payments' => fn ($q) => $q->where('status', 'initial')->with('entries')])
            ->get()
            ->map(function ($contract) use ($today) {
                $payments = $contract->payments->map(function ($p) use ($today) {
                    $due = Carbon::parse($p->to_date, 'Asia/Yerevan')->startOfDay();
                    $isPaid = $p->status === 'completed';
                    $entriesPaid = (float) $p->entries->sum('amount');

                    return [
                        'id'           => $p->id,
                        'status'       => $p->status,
                        'date'         => $p->date,
                        'to_date'      => $p->to_date,
                        'amount'       => (float) $p->amount,
                        'entries_paid' => $entriesPaid,
                        'entries'      => $p->entries->map(fn ($e) => ['id' => $e->id, 'amount' => (float) $e->amount])->values(),
                        'unpaid_overdue' => !$isPaid && $due->lt($today),
                        'remaining'    => $isPaid ? 0 : max(0, (float) $p->amount - $entriesPaid),
                    ];
                });

                $overduePayments = $payments->where('unpaid_overdue', true);

                return [
                    'id'                  => $contract->id,
                    'num'                 => $contract->num,
                    'unpaid_overdue_debt' => round($overduePayments->sum('remaining'), 2),
                    'payments'            => $payments->values(),
                ];
            });

        return response()->json([
            'client_id'                => $client->id,
            'current_classification'   => $client->classification?->name,
            'max_overdue_days'         => $maxOverdueDays,
            'computed_classification'  => $service->classificationByOverdue($maxOverdueDays)->name,
            'contracts'                => $contracts,
        ]);
    }

    public function getPrepayments(Request $request): JsonResponse
    {
        $request->validate([
            'status'      => 'nullable|in:paid,unpaid',
            'contract_id' => 'nullable|integer',
            'contract_num'=> 'nullable|string|max:255',
            'client'      => 'nullable|string|max:255',
            'cash'        => 'nullable|boolean',
            'due_from'    => 'nullable|date',
            'due_to'      => 'nullable|date',
            'paid_from'   => 'nullable|date',
            'paid_to'     => 'nullable|date',
            'amount_min'  => 'nullable|numeric',
            'amount_max'  => 'nullable|numeric',
        ]);

        $prepayments = Prepayment::select(
            'id',
            'contract_id',
            'amount',
            'principal_amount',
            'interest_amount',
            'due_date',
            'status',
            'paid_at',
        )
            ->with([
                'contract:id,num,client_id',
                'contract.client:id,name,surname',
            ])
            ->whereHas('contract', function ($query) {
                $query->where('pawnshop_id', auth()->user()->pawnshop_id);
            })
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('contract_id'), fn($q) => $q->where('contract_id', $request->query('contract_id')))
            ->when($request->filled('contract_num'), fn($q) => $q->whereHas('contract', function ($query) use ($request) {
                $query->where('num', 'like', '%' . $request->query('contract_num') . '%');
            }))
            ->when($request->filled('client'), fn($q) => $q->whereHas('contract.client', function ($query) use ($request) {
                $search = '%' . $request->query('client') . '%';
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', $search)
                        ->orWhere('surname', 'like', $search)
                        ->orWhere(DB::raw("CONCAT(name, ' ', surname)"), 'like', $search);
                });
            }))
            ->when($request->filled('cash'), fn($q) => $q->where('cash', $request->boolean('cash')))
            ->when($request->filled('due_from'), fn($q) => $q->whereDate('due_date', '>=', $request->query('due_from')))
            ->when($request->filled('due_to'), fn($q) => $q->whereDate('due_date', '<=', $request->query('due_to')))
            ->when($request->filled('paid_from'), fn($q) => $q->whereDate('paid_at', '>=', $request->query('paid_from')))
            ->when($request->filled('paid_to'), fn($q) => $q->whereDate('paid_at', '<=', $request->query('paid_to')))
            ->when($request->filled('amount_min'), fn($q) => $q->where('amount', '>=', $request->query('amount_min')))
            ->when($request->filled('amount_max'), fn($q) => $q->where('amount', '<=', $request->query('amount_max')))
            ->orderBy('due_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'prepayments' => $prepayments,
        ]);
    }
    public function getContracts(): JsonResponse
    {
        $contracts = Contract::with('client:id,name,surname')
            ->get(['id', 'num', 'client_id', 'provided_amount', 'estimated_amount','date']);

        $regular = $contracts->map(fn($c) => [
            'id' => $c->id,
            'num' => $c->num,
            'client_name' => $c->client->name ?? null,
            'client_surname' => $c->client->surname ?? null,
            'provided_amount' => $c->provided_amount,
            'estimated_amount' => $c->estimated_amount,
            'date' => $c->date,
        ]);


        $ndm = LoanNdm::with('client:id,name,surname')
            ->get([
                'id',
                'contract_number',
                'client_id',
                'amount',
                'interest_rate',
                'interest_amount',
                'income',
                'contract_date',
                'maturity_date'
            ]);

        $ndmFormatted = $ndm->map(fn($n) => [
            'id' => $n->id,
            'contract_number' => $n->contract_number,
            'client_name' => $n->client->name ?? null,
            'client_surname' => $n->client->surname ?? null,
            'amount' => $n->amount,
            'interest_rate' => $n->interest_rate,
            'interest_amount' => $n->interest_amount,
            'income' => $n->income,
            'contract_date' => $n->contract_date,
            'maturity_date' => $n->maturity_date,
        ]);


        return response()->json([
            'contracts' => [
                'regular' => $regular,
                'ndm' => $ndmFormatted,
            ],
            'totals' => [
                'regular' => $regular->count(),
                'ndm' => $ndmFormatted->count(),
                'all' => $regular->count() + $ndmFormatted->count()
            ]
        ]);
    }


}
