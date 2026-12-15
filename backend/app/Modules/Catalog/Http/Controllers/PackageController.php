<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Http\Requests\RecordPackagePriceRequest;
use App\Modules\Catalog\Http\Requests\StorePackageRequest;
use App\Modules\Catalog\Http\Requests\StorePackageVersionRequest;
use App\Modules\Catalog\Http\Requests\UpdatePackageRequest;
use App\Modules\Catalog\Http\Resources\PackageResource;
use App\Modules\Catalog\Http\Resources\PackageVersionResource;
use App\Modules\Catalog\Http\Resources\PriceRecordResource;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Services\ManageCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * HTTP surface for package catalog administration (C2-T1).
 *
 * Authorization is enforced server-side by PackagePolicy through
 * ManageCatalogService; this controller only validates input,
 * delegates, and maps results. There is no delete endpoint:
 * packages are deactivated instead, preserving history. Composition
 * changes create a new version; price changes append a new price
 * record — prior versions and prices are never edited.
 */
class PackageController extends Controller
{
    public function __construct(
        protected ManageCatalogService $service,
    ) {}

    /**
     * List packages with price history and composition versions.
     */
    public function index(): AnonymousResourceCollection
    {
        return PackageResource::collection($this->service->listPackages(request()->user()));
    }

    /**
     * Create a package with its initial price record and first
     * composition version.
     */
    public function store(StorePackageRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $package = $this->service->createPackage(
            $request->user(),
            $validated,
            $validated['components'] ?? [],
        );

        return response()->json([
            'package' => new PackageResource($package),
        ], 201);
    }

    /**
     * Show one package with price history and versions.
     */
    public function show(Package $package): JsonResponse
    {
        $package = $this->service->findPackage(request()->user(), $package);

        return response()->json([
            'package' => new PackageResource($package),
        ]);
    }

    /**
     * Update package definition fields. A unit_price here is
     * recorded as a new effective-dated price record.
     */
    public function update(UpdatePackageRequest $request, Package $package): JsonResponse
    {
        $package = $this->service->updatePackage($request->user(), $package, $request->validated());

        return response()->json([
            'package' => new PackageResource($package),
        ]);
    }

    /**
     * Record a new effective-dated price for the package.
     */
    public function recordPrice(RecordPackagePriceRequest $request, Package $package): JsonResponse
    {
        $validated = $request->validated();

        $record = $this->service->recordPackagePrice(
            $request->user(),
            $package,
            $validated['unit_price'],
            $validated['effective_from'] ?? null,
            $validated['effective_to'] ?? null,
        );

        return response()->json([
            'price_record' => new PriceRecordResource($record),
        ], 201);
    }

    /**
     * Create a new composition version for the package.
     */
    public function storeVersion(StorePackageVersionRequest $request, Package $package): JsonResponse
    {
        $validated = $request->validated();

        $version = $this->service->createPackageVersion(
            $request->user(),
            $package,
            $validated['components'] ?? [],
            [
                'effective_from' => $validated['effective_from'] ?? null,
                'effective_to' => $validated['effective_to'] ?? null,
            ],
        );

        return response()->json([
            'version' => new PackageVersionResource($version),
        ], 201);
    }

    /**
     * Deactivate the package so it cannot be newly ordered.
     */
    public function deactivate(Package $package): JsonResponse
    {
        $package = $this->service->deactivatePackage(request()->user(), $package);

        return response()->json([
            'package' => new PackageResource($package),
        ]);
    }

    /**
     * Reactivate a deactivated package.
     */
    public function reactivate(Package $package): JsonResponse
    {
        $package = $this->service->reactivatePackage(request()->user(), $package);

        return response()->json([
            'package' => new PackageResource($package),
        ]);
    }
}
