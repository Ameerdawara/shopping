<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSize;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
  use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Services\ImageOptimizer;
class ProductController extends Controller
{
    /**
     * عرض جميع المنتجات مع الصور والمقاسات
     */
    public function index(Request $request)
    {
        $query = Product::with(['images', 'sizes', 'activeOffer', 'category']);

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        return ProductResource::collection(
            $query->limit(10)->get()
        );
    }

    /**
     * عرض منتج واحد حسب الـ ID
     */
   public function show($productId)
{
    // جلب المنتج مع العلاقات المطلوبة
    $product = Product::with(['images', 'sizes', 'category'])->find($productId);

    if (!$product) {
        return response()->json([
            'message' => 'المنتج غير موجود'
        ], 404);
    }

    return new ProductResource($product);
}

    /**
     * إنشاء منتج مع صور ومقاسات
     */
    public function store(Request $request)
    {
        $this->authorize('create', Product::class);

        $data = $request->validate([
            // بيانات المنتج
            'name'        => 'required|string|max:255',
            'description' => 'required|string',
            'price'       => 'required|numeric|min:0',
            // عملة السعر المُدخل: دولار أو ليرة سورية (افتراضياً SYP إن لم تُرسل)
            'currency'    => 'nullable|in:USD,SYP',
            // التصنيف: يقبل category_id (الطريقة الجديدة) أو category كنص (توافق مع عملاء API القدامى)
            'category_id' => 'nullable|exists:categories,id',
            'category'    => 'required_without:category_id|nullable|string|max:255',
            'brand'       => 'nullable|string|max:255',

            // الصور + اللون
            'images'               => 'required|array|min:1',
            'images.*.file'        => 'required|image|mimes:jpg,jpeg,png,webp|max:10240',
            'images.*.color'       => 'nullable|string|max:50',

            // المقاسات
            'sizes'                => 'nullable|array|min:1',
            'sizes.*.size'         => 'nullable|string|max:50',
        ]);

        $category = $this->resolveCategory($data);

        // إنشاء المنتج
        $product = Product::create([
            'name'        => $data['name'],
            'description' => $data['description'],
            'price'       => $data['price'],
            'currency'    => $data['currency'] ?? 'SYP',
            'category_id' => $category?->id,
            'category'    => $category?->name, // يبقى العمود النصي متزامناً لأي كود قديم ما زال يقرأه مباشرة
            'brand'       => $data['brand'] ?? 'N/A',
            'buyCount'    => 0,
        ]);

        // حفظ الصور مع اللون
        foreach ($data['images'] as $img) {
            $path = ImageOptimizer::store($img['file'], 'products', 1280, 80);

            $product->images()->create([
                'image' => $path,
                'color' => $img['color'] ?? null, // اللون اختياري
            ]);
        }

        // حفظ المقاسات
        if (!empty($data['sizes'])) {
            foreach ($data['sizes'] as $size) {
                $product->sizes()->create([
                    'size' => $size['size'],
                ]);
            }
        }


        return new ProductResource(
            $product->load(['images', 'sizes', 'category'])
        );
    }
    /**
     * تحديث منتج (Admin فقط)
     */
    public function update(Request $request, Product $product)
    {
        $this->authorize('update', $product);

        $data = $request->validate([
            // بيانات المنتج
            'name'        => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'price'       => 'sometimes|numeric|min:0',
            'currency'    => 'sometimes|in:USD,SYP',
            'category_id' => 'sometimes|nullable|exists:categories,id',
            'category'    => 'sometimes|nullable|string|max:255',
            'brand'       => 'sometimes|string|max:255',
            'buyCount'    => 'sometimes|integer|min:0',

            // الصور + اللون (اختياري)
            'images'               => 'sometimes|array|min:1',
            'images.*.file'        => 'required|image|mimes:jpg,jpeg,png,webp|max:10240',
            'images.*.color'       => 'nullable|string|max:50',

            // المقاسات (اختياري)
            'sizes'                => 'sometimes|array|min:1',
            'sizes.*.size'         => 'required|string|max:50',

            // مزامنة المقاسات: sync_sizes=1 تستبدل القائمة كاملة (حتى لو فارغة)
            'sync_sizes'           => 'sometimes|boolean',

            // إدارة الصور الحالية: حذف صور بالمعرّف + تغيير ألوانها (المفتاح = id الصورة)
            'remove_image_ids'     => 'sometimes|array',
            'remove_image_ids.*'   => 'integer',
            'image_colors'         => 'sometimes|array',
            'image_colors.*'       => 'nullable|string|max:50',
        ]);

        /* تحديث بيانات المنتج الأساسية */
        $updatePayload = collect($data)->except(['images', 'sizes', 'category', 'category_id', 'sync_sizes', 'remove_image_ids', 'image_colors'])->toArray();

        // نحدّث التصنيف فقط إذا تم إرساله فعلاً في الطلب، لتجنب مسحه بالخطأ عند تحديث حقول أخرى
        if (array_key_exists('category_id', $data) || array_key_exists('category', $data)) {
            $category = $this->resolveCategory($data);
            $updatePayload['category_id'] = $category?->id;
            $updatePayload['category']    = $category?->name;
        }

        // ----- يجب أن يبقى للمنتج صورة واحدة على الأقل بعد التعديل -----
        $removeIds = collect($data['remove_image_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $removingCount = $removeIds->isEmpty()
            ? 0
            : $product->images()->whereIn('id', $removeIds)->count();
        $remaining = $product->images()->count() - $removingCount + count($data['images'] ?? []);

        if ($remaining < 1) {
            return response()->json([
                'message' => 'يجب أن يحتفظ المنتج بصورة واحدة على الأقل',
                'errors'  => ['images' => ['يجب أن يحتفظ المنتج بصورة واحدة على الأقل']],
            ], 422);
        }

        DB::transaction(function () use ($product, $updatePayload, $data, $removeIds, $request) {
            $product->update($updatePayload);

            /* المقاسات: استبدال كامل عند sync_sizes أو عند إرسال sizes (سلوك قديم) */
            if ($request->boolean('sync_sizes') || array_key_exists('sizes', $data)) {
                $product->sizes()->delete();

                foreach ($data['sizes'] ?? [] as $size) {
                    $product->sizes()->create([
                        'size' => $size['size'],
                    ]);
                }
            }

            /* تغيير ألوان الصور الحالية (فقط صور هذا المنتج) */
            foreach ($data['image_colors'] ?? [] as $imageId => $color) {
                $product->images()->whereKey($imageId)->update(['color' => $color ?: null]);
            }

            /* حذف الصور المطلوبة من قاعدة البيانات. ملفات الصور تبقى على القرص عمداً
               حتى لا تنكسر صور سجل الطلبات القديمة. */
            if ($removeIds->isNotEmpty()) {
                $product->images()->whereIn('id', $removeIds)->delete();
            }

            /* إضافة صور جديدة (اللون اختياري) */
            foreach ($data['images'] ?? [] as $img) {
                $path = ImageOptimizer::store($img['file'], 'products', 1280, 80);

                $product->images()->create([
                    'image' => $path,
                    'color' => $img['color'] ?? null,
                ]);
            }
        });

        return new ProductResource(
            $product->load(['images', 'sizes', 'category'])
        );
    }
    /**
     * حذف منتج (Admin فقط)
     */


public function destroy(Product $product)
{
    $this->authorize('delete', $product);

    // 🔴 منع الحذف إذا المنتج مرتبط بطلبات قيد الانتظار فعلياً (لا زالت قابلة للتعديل من العميل)
    $hasActiveOrders = $product->orderItems()
        ->whereHas('order', function ($q) {
            $q->where('status', 'pending');
        })
        ->exists();

    if ($hasActiveOrders) {
        return response()->json([
            'message' => 'لا يمكن حذف المنتج لأنه مرتبط بطلبات قيد الانتظار'
        ], 409);
    }

    // ✅ Soft Delete فقط: المنتج يختفي من واجهة المتجر (index/show)
    // لكن صفه يبقى في قاعدة البيانات، فتبقى بيانات المنتج (الاسم، الصورة، السعر)
    // كما هي في سجل الطلبات القديمة دون أي تكرار أو نسخ إضافي للبيانات.
    // لذلك لا نحذف عناصر الطلبات ولا نحذف صورة المنتج من التخزين هنا.
    $product->delete();

    return response()->json([
        'message' => 'تم حذف المنتج بنجاح'
    ]);
}


    // ProductController.php
    public function byCategory($category)
    {
        $categoryModel = is_numeric($category)
            ? Category::find($category)
            : Category::where('slug', $category)->first();

        if (!$categoryModel) {
            return response()->json([
                'message' => 'التصنيف غير موجود'
            ], 404);
        }

        return ProductResource::collection(
            Product::with(['images', 'activeOffer', 'category'])
                ->where('category_id', $categoryModel->id)
                ->get()
        );
    }

    /**
     * يحوّل بيانات التصنيف القادمة من الطلب (category_id الجديد أو category النصي القديم)
     * إلى موديل Category واحد، منشئاً تصنيفاً جديداً تلقائياً إذا كان النص غير موجود بعد.
     */
    private function resolveCategory(array $data): ?Category
    {
        if (!empty($data['category_id'])) {
            return Category::find($data['category_id']);
        }

        if (!empty($data['category'])) {
            return Category::firstOrCreate(
                ['name' => $data['category']],
                ['slug' => Str::slug($data['category'])]
            );
        }

        return null;
    }
}
