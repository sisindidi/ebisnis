<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Outlet extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'location',
        'image',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    private static bool $schemaChecked = false;

    public static function ensureLocationColumn(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        $flagFile = sys_get_temp_dir() . '/esa_outlets_location_v1.flag';
        if (@file_exists($flagFile)) {
            return;
        }

        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'pgsql') {
                DB::statement('ALTER TABLE public.outlets ADD COLUMN IF NOT EXISTS location VARCHAR(255)');
            } elseif (! Schema::hasColumn('outlets', 'location')) {
                Schema::table('outlets', function ($table) {
                    $table->string('location')->nullable();
                });
            }

            $defaults = [
                1 => [
                    'location' => 'Lantai 1 • Dekat Pintu Masuk',
                    'description' => 'Menyediakan aneka burger, ayam krispi, camilan ringan, serta berbagai pilihan minuman segar.',
                ],
                2 => [
                    'location' => 'Lantai 1 • Deretan No. 02',
                    'description' => 'Menawarkan berbagai hidangan seperti baso aci, baso urat, mi ayam gurih, dan aneka jajanan lezat.',
                ],
                3 => [
                    'location' => 'Lantai 1 • Deretan No. 03',
                    'description' => 'Menyajikan aneka menu rumahan seperti ayam cabe hijau, ayam bawang putih, aneka gorengan, dan minuman.',
                ],
                4 => [
                    'location' => 'Lantai 1 • Deretan No. 04',
                    'description' => 'Menyediakan beragam hidangan favorit seperti nasi goreng, kwetiau, mi goreng, serta aneka makanan lainnya.',
                ],
            ];

            foreach ($defaults as $id => $meta) {
                DB::table('outlets')
                    ->where('id', $id)
                    ->whereNull('location')
                    ->update([
                        'location' => $meta['location'],
                        'description' => $meta['description'],
                    ]);
            }

            @file_put_contents($flagFile, '1');
        } catch (\Throwable) {
            // Ignore if read-only or offline
        }
    }

    public static function resolveImageUrl(?string $imageVal, int $id = 0, string $name = ''): string
    {
        if (! empty($imageVal)) {
            if (str_starts_with($imageVal, 'http') || str_starts_with($imageVal, 'data:image/')) {
                return $imageVal;
            }
            $trimmed = ltrim($imageVal, '/');
            if (file_exists(public_path($trimmed))) {
                return asset($trimmed);
            }
            if (file_exists(public_path('images/' . $trimmed))) {
                return asset('images/' . $trimmed);
            }
            if (file_exists(public_path('storage/' . $trimmed))) {
                return asset('storage/' . $trimmed);
            }

            return url('/media/' . $trimmed);
        }

        $low = strtolower($name);
        if ($id === 1 || str_contains($low, 'esa')) {
            return asset('images/esacorner.jpg');
        }
        if ($id === 2 || str_contains($low, 'mamici')) {
            return asset('images/kedaimamici.jpg');
        }
        if ($id === 3 || str_contains($low, 'nur') || str_contains($low, 'teh')) {
            return asset('images/kantintehnur.jpg');
        }
        if ($id === 4 || str_contains($low, 'yanti')) {
            return asset('images/kedaibuyanti.jpg');
        }

        return asset('images/kampus-esaunggul.jpg');
    }

    protected static function booted(): void
    {
        static::creating(function (Outlet $outlet) {
            if (empty($outlet->slug)) {
                $baseSlug = Str::slug($outlet->name) ?: 'outlet';
                $slug = $baseSlug;
                $counter = 2;
                while (static::where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $counter;
                    $counter++;
                }
                $outlet->slug = $slug;
            }
        });
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function menus(): HasMany
    {
        return $this->hasMany(Menu::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
