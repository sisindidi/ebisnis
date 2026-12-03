<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use Illuminate\Support\Facades\DB;

class OutletController extends Controller
{
    public function index()
    {
        $collectedMenus = collect();
        $dbHealthy = true;

        $featuredTargets = [
            1 => ['ayam geprek', 'ayam popcorn'],
            2 => ['cimol', 'otak otak'],
            3 => ['ayam bawang putih', 'ayam cabe hijau'],
            4 => ['nasi goreng', 'kwetiau goreng'],
        ];

        try {
            Outlet::ensureLocationColumn();

            $outlets = Outlet::with(['menus' => function ($q) {
                $q->orderBy('id');
            }])
                ->orderBy('id')
                ->get();

            foreach ($outlets as $outlet) {
                if (! ($outlet->is_active ?? true)) {
                    continue;
                }
                $targetNames = $featuredTargets[$outlet->id] ?? [];
                $pickedForOutlet = 0;

                foreach ($targetNames as $targetName) {
                    $matched = $outlet->menus->first(fn ($m) => strtolower(trim($m->name)) === $targetName);
                    if ($matched) {
                        $matched->setRelation('outlet', $outlet);
                        $collectedMenus->push($matched);
                        $pickedForOutlet++;
                    }
                }

                if ($pickedForOutlet < 2) {
                    $existingIds = $collectedMenus->pluck('id')->all();
                    foreach ($outlet->menus as $menu) {
                        if ($pickedForOutlet >= 2) {
                            break;
                        }
                        if (! in_array($menu->id, $existingIds, true)) {
                            $menu->setRelation('outlet', $outlet);
                            $collectedMenus->push($menu);
                            $existingIds[] = $menu->id;
                            $pickedForOutlet++;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $dbHealthy = false;
            $outlets = collect();
        }

        if ($outlets->isEmpty()) {
            $outlets = collect([
                (object) ['id' => 1, 'name' => 'Esa Corner', 'location' => 'Lantai 1 • Dekat Pintu Masuk', 'is_active' => true, 'image' => null, 'description' => 'Menyediakan aneka burger, ayam krispi, camilan ringan, serta berbagai pilihan minuman segar.'],
                (object) ['id' => 2, 'name' => 'Kantin Mamici', 'location' => 'Lantai 1 • Deretan No. 02', 'is_active' => true, 'image' => null, 'description' => 'Menawarkan berbagai hidangan seperti baso aci, baso urat, mi ayam gurih, dan aneka jajanan lezat.'],
                (object) ['id' => 3, 'name' => 'Kantin Teh Nur', 'location' => 'Lantai 1 • Deretan No. 03', 'is_active' => true, 'image' => null, 'description' => 'Menyajikan aneka menu rumahan seperti ayam cabe hijau, ayam bawang putih, aneka gorengan, dan minuman.'],
                (object) ['id' => 4, 'name' => 'Kedai Bu Yanti', 'location' => 'Lantai 1 • Deretan No. 04', 'is_active' => true, 'image' => null, 'description' => 'Menyediakan beragam hidangan favorit seperti nasi goreng, kwetiau, mi goreng, serta aneka makanan lainnya.'],
            ]);
        }

        $response = response()->view('index', compact('outlets', 'collectedMenus'));
        if ($dbHealthy && $collectedMenus->isNotEmpty()) {
            $response->header('Cache-Control', 'public, max-age=0, s-maxage=15, stale-while-revalidate=120');
        }

        return $response;
    }

    public function serveMedia(string $path)
    {
        $clean = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($clean === '') {
            abort(404);
        }

        $key = strlen('fs:' . $clean) <= 245 ? ('fs:' . $clean) : ('fs:h:' . sha1($clean));

        try {
            $row = DB::table('cache')->where('key', $key)->first(['value']);
        } catch (\Throwable) {
            abort(404);
        }

        if (! $row) {
            abort(404);
        }

        $decoded = json_decode($row->value, true);
        if (! is_array($decoded) || empty($decoded['d'])) {
            abort(404);
        }

        $bytes = base64_decode((string) $decoded['d'], true);
        if ($bytes === false) {
            abort(404);
        }

        $mime = (string) ($decoded['m'] ?? 'image/jpeg');

        return response($bytes, 200)
            ->header('Content-Type', $mime)
            ->header('Content-Length', (string) strlen($bytes))
            ->header('Cache-Control', 'public, max-age=31536000, s-maxage=31536000, immutable');
    }
}