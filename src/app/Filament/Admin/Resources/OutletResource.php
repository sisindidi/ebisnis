<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\OutletResource\Pages;
use App\Models\Outlet;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OutletResource extends Resource
{
    protected static ?string $model = Outlet::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Outlets';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        Outlet::ensureLocationColumn();

        $query = parent::getEloquentQuery();

        $user = auth()->user();
        if (! $user?->isSuperAdmin() && $user?->outlet_id) {
            $query->where('id', $user->outlet_id);
        }

        return $query;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    public static function form(Form $form): Form
    {
        Outlet::ensureLocationColumn();

        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Nama Outlet')
                    ->placeholder('Contoh: Kantin Bunda')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('location')
                    ->label('Lokasi Outlet')
                    ->placeholder('Contoh: Lantai 1 • Deretan No. 05')
                    ->required()
                    ->maxLength(255),

                Forms\Components\Toggle::make('is_active')
                    ->label('Tanda Buka (Status Operasional)')
                    ->helperText('Aktifkan jika stan sedang BUKA. Matikan jika stan sedang TUTUP.')
                    ->default(true),

                Forms\Components\FileUpload::make('image')
                    ->label('Foto Outlet')
                    ->image()
                    ->imageResizeMode('contain')
                    ->imageResizeTargetWidth('900')
                    ->imageResizeTargetHeight('900')
                    ->imageResizeUpscale(false)
                    ->disk('db')
                    ->directory('outlets')
                    ->maxSize(10240)
                    ->helperText('Unggah foto stan kantin (otomatis disesuaikan ukurannya).')
                    ->nullable(),

                Forms\Components\Textarea::make('description')
                    ->label('Keterangan Outlet')
                    ->placeholder('Contoh: Menyediakan aneka hidangan nasi, lauk rumahan, camilan hangat, serta minuman segar.')
                    ->rows(3)
                    ->maxLength(500)
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label('Foto')
                    ->size(60)
                    ->getStateUsing(fn (Outlet $record): string => Outlet::resolveImageUrl($record->image, (int) $record->id, (string) $record->name))
                    ->extraImgAttributes(['class' => 'rounded-xl object-cover border border-[#DCEAF7]', 'loading' => 'lazy']),

                Tables\Columns\TextColumn::make('name')
                    ->label('Nama Outlet')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('location')
                    ->label('Lokasi')
                    ->icon('heroicon-m-map-pin')
                    ->searchable()
                    ->placeholder('Lantai 1 • Area Kantin'),

                Tables\Columns\TextColumn::make('description')
                    ->label('Keterangan Outlet')
                    ->limit(50)
                    ->wrap()
                    ->toggleable(),

                Tables\Columns\ToggleColumn::make('is_active')
                    ->label('Buka / Tutup')
                    ->onColor('success')
                    ->offColor('danger')
                    ->onIcon('heroicon-m-check')
                    ->offIcon('heroicon-m-x-mark'),

                Tables\Columns\TextColumn::make('status_badge')
                    ->label('Status')
                    ->state(fn (Outlet $record): bool => (bool) $record->is_active)
                    ->badge()
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'BUKA' : 'TUTUP'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Dibuat Pada')
                    ->dateTime('d M Y H:i')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'asc')
            ->filters([
                Tables\Filters\SelectFilter::make('is_active')
                    ->label('Status Operasional')
                    ->options([
                        '1' => 'BUKA',
                        '0' => 'TUTUP',
                    ]),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn () => auth()->user()?->isSuperAdmin() ?? false),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => auth()->user()?->isSuperAdmin() ?? false),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOutlets::route('/'),
            'create' => Pages\CreateOutlet::route('/create'),
            'edit' => Pages\EditOutlet::route('/{record}/edit'),
        ];
    }
}
