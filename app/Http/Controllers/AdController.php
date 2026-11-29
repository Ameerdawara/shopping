<?php

namespace App\Http\Controllers;

use App\Models\Ad;
use App\Http\Requests\StoreAdRequest;
use App\Http\Requests\UpdateAdRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\ImageOptimizer;

class AdController extends Controller
{
    public function index()
    {
        // ترتيب الأدمن أولاً، ثم الأحدث (نفس السلوك القديم للإعلانات المتساوية)
        $ads = Ad::where('active', true)
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'ads' => $ads
        ]);
    }



    public function store(StoreAdRequest $request)
    {
        $this->authorize('create', Ad::class);

        $request->validate([
            'description' => 'nullable|string|max:1000',
            'settings'    => 'nullable|string',
            'position'    => 'nullable|in:first,last',
        ]);

        $data = [];

        $data['title'] = $request->title;
        $data['description'] = $request->description;
        $data['settings'] = $this->sanitizeSettings($request->input('settings'));

        // first = قبل كل الإعلانات، last = بعدها
        $data['sort_order'] = $request->input('position') === 'last'
            ? ((int) Ad::max('sort_order')) + 1
            : ((int) Ad::min('sort_order')) - 1;

        if ($request->hasFile('image')) {
            $data['image'] = ImageOptimizer::store($request->file('image'), 'ads', 1600, 80);
        }

        $ad = Ad::create($data);

        return response()->json([
            'message' => 'تم إنشاء الإعلان بنجاح',
            'ad' => $ad
        ]);
    }


    public function update(UpdateAdRequest $request, Ad $ad)
    {
        $this->authorize('update', $ad);

        $data = $request->validated();
        unset($data['image']);

        if ($request->has('settings')) {
            $data['settings'] = $this->sanitizeSettings($request->input('settings'));
        }

        $oldImage = null;

        if ($request->hasFile('image')) {
            $oldImage = $ad->image;
            $data['image'] = ImageOptimizer::store($request->file('image'), 'ads', 1600, 80);
        }

        $ad->update($data);

        if ($oldImage) {
            ImageOptimizer::delete($oldImage);
        }

        return response()->json([
            'message' => 'تم تعديل الإعلان بنجاح',
            'ad' => $ad
        ]);
    }


    /**
     * حفظ ترتيب الإعلانات: order = [id1, id2, ...] (الأول في المصفوفة يظهر أولاً)
     */
    public function reorder(Request $request)
    {
        $this->authorize('create', Ad::class); // نفس صلاحية الأدمن المستخدمة في store

        $data = $request->validate([
            'order'   => 'required|array|min:1',
            'order.*' => 'integer|exists:ads,id',
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['order'] as $position => $id) {
                Ad::where('id', $id)->update(['sort_order' => $position]);
            }
        });

        return response()->json([
            'message' => 'تم حفظ الترتيب'
        ]);
    }


    public function destroy(Ad $ad)
    {
        $this->authorize('delete', $ad);

        $oldImage = $ad->image;

        $ad->delete();

        ImageOptimizer::delete($oldImage);

        return response()->json([
            'message' => 'تم حذف الإعلان بنجاح'
        ]);
    }

    /**
     * يقبل JSON من الفرونت ويحتفظ فقط بالمفاتيح المسموحة وبقيم مضبوطة.
     */
    private function sanitizeSettings($raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return null;
        }

        $enum  = fn ($v, array $allowed, $def) => in_array($v, $allowed, true) ? $v : $def;
        $range = fn ($v, $min, $max, $def) => is_numeric($v) ? max($min, min($max, (int) $v)) : $def;

        return [
            'fit'       => $enum($raw['fit'] ?? null, ['cover', 'contain'], 'cover'),
            'posX'      => $range($raw['posX'] ?? null, 0, 100, 50),
            'posY'      => $range($raw['posY'] ?? null, 0, 100, 50),
            'zoom'      => $range($raw['zoom'] ?? null, 100, 250, 100),
            'textAlign' => $enum($raw['textAlign'] ?? null, ['start', 'center', 'end'], 'start'),
            'vAlign'    => $enum($raw['vAlign'] ?? null, ['top', 'center', 'bottom'], 'center'),
            'textSize'  => $enum($raw['textSize'] ?? null, ['sm', 'md', 'lg'], 'md'),
            'textColor' => (isset($raw['textColor']) && preg_match('/^#[0-9a-fA-F]{6}$/', $raw['textColor']))
                ? $raw['textColor'] : '#ffffff',
            'overlay'   => $range($raw['overlay'] ?? null, 0, 90, 45),
        ];
    }
}
