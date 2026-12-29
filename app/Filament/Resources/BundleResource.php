<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BundleResource\Pages;
use App\Filament\Resources\BundleResource\RelationManagers;
use App\Models\Bundle;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use BackedEnum;

class BundleResource extends Resource
{
    protected static ?string $model = Bundle::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cube';
    protected static UnitEnum|string|null $navigationGroup = 'Main';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\Select::make('application_id')
                    ->relationship(
                        name: 'application',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query) => $query->where('user_id', auth()->id()),
                    )
                    ->live()
                    ->required(),
                Forms\Components\Select::make('channel_id')
                    ->relationship(
                        name: 'channel',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query, \Filament\Schemas\Components\Utilities\Get $get) => $query->where('application_id', $get('application_id'))
                    )
                    ->nullable(),
                Forms\Components\TextInput::make('name')
                    ->placeholder('v1.0.0')
                    ->hint('This is the version of the bundle')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Textarea::make('description')
                    ->columnSpanFull()
                    ->maxLength(255),
                Forms\Components\Toggle::make('is_pinned')
                    ->label('Pin bundle')
                    ->helperText('Keep this bundle when automatic retention runs.'),
                Forms\Components\FileUpload::make('file_path')
                    ->required()
                    ->maxSize(1024 * 1024 * 10) // 10MB
                    ->disk('public')
                    ->directory('bundles')
                    ->columnSpanFull(),

            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('channel.name')
                    ->label('Channel')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime(),
                Tables\Columns\TextColumn::make('size')
                    ->sortable()
                    ->formatStateUsing(function ($state) {
                        return $state > 1024 * 1024 ? round($state / (1024 * 1024), 2) . ' MB' : round($state / 1024) . ' KB';
                    }),
                Tables\Columns\IconColumn::make('file_path')
                    ->label('File')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->url(fn(Bundle $record): string => asset('storage/' . $record->file_path))
                    ->openUrlInNewTab(),
                Tables\Columns\TextColumn::make('name'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('application_id')
                    ->label('Application')
                    ->relationship(
                        name: 'application',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query) => $query->where('user_id', auth()->id()),
                    )
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('channel_id')
                    ->label('Channel')
                    ->relationship('channel', 'name')
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('created_at')
                    ->label('Time Period')
                    ->options([
                        'today' => 'Today',
                        'week' => 'This Week',
                        'month' => 'This Month',
                        'year' => 'This Year',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value']) {
                            'today' => $query->whereDate('created_at', now()),
                            'week' => $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]),
                            'month' => $query->whereMonth('created_at', now()->month),
                            'year' => $query->whereYear('created_at', now()->year),
                            default => $query
                        };
                    })
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (Auth::user()?->is_admin) {
            return $query;
        }

        return $query->whereHas('application', fn(Builder $query) => $query->where('user_id', Auth::id()))->orderBy('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBundles::route('/'),
            'create' => Pages\CreateBundle::route('/create'),
            'edit' => Pages\EditBundle::route('/{record}/edit'),
        ];
    }
}
