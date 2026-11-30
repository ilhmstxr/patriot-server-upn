<?php

namespace App\Filament\Resources\Penugasans\Pages;

use App\Filament\Resources\Penugasans\PenugasanResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;

class ListPenugasans extends ListRecords
{
    protected static string $resource = PenugasanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_rekap_gabungan')
                ->label('Export Rekap Gabungan (.xlsx)')
                ->icon('heroicon-o-document-chart-bar')
                ->color('success')
                ->action(function (): void {
                    $this->dispatch(
                        'penugasan-rekap:start-export',
                        filters: $this->getCurrentExportFilters(),
                    );
                }),
            CreateAction::make(),
        ];
    }

    /**
     * Ambil filter & pencarian aktif pada tabel Daftar Penugasan agar export selalu selaras dengan tampilan admin.
     */
    protected function getCurrentExportFilters(): array
    {
        $filters = [];

        $tahun = $this->tableFilters['tahun_periode']['value'] ?? null;
        if (filled($tahun)) {
            $filters['tahun_periode'] = (int) $tahun;
        }

        $status = $this->tableFilters['status']['value'] ?? null;
        if (filled($status)) {
            $filters['status'] = (string) $status;
        }

        $search = is_string($this->tableSearch) ? trim($this->tableSearch) : '';
        if ($search !== '') {
            $filters['search'] = $search;
        }

        return $filters;
    }

    public function getFooter(): ?View
    {
        return view('filament.resources.penugasans.rekap-export-handler', [
            'metaUrl' => route('admin.penugasan.rekap-export.meta'),
            'chunkUrl' => route('admin.penugasan.rekap-export.chunk'),
        ]);
    }
}
