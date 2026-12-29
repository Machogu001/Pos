<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class MpesaTransactionsExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithCustomValueBinder, WithColumnFormatting, WithColumnWidths, WithStyles
{
    private Builder $query;

    private array $filters;

    public function __construct(Builder $query, array $filters)
    {
        $this->query = $query;
        $this->filters = $filters;
    }

    public function query()
    {
        return clone $this->query;
    }

    public function headings(): array
    {
        $rows = [[__('payment.mpesa_transactions')], [__('payment.mpesa_transactions_export_filters')]];
        foreach ($this->filters as $label => $value) {
            $rows[] = [$label, $value];
        }
        $rows[] = $this->columns();

        return $rows;
    }

    public function filters(): array
    {
        return $this->filters;
    }

    public function columns(): array
    {
        return [
            __('messages.date'), __('messages.location'), __('payment.mpesa_transactions_type'),
            __('payment.mpesa_transactions_payer'), __('payment.mpesa_phone'),
            __('payment.mpesa_transactions_amount'), __('payment.mpesa_receipt'),
            __('messages.status'), __('payment.mpesa_transactions_sale'),
        ];
    }

    public function map($transaction): array
    {
        $status = ucfirst($transaction->status ?: '—');
        if ($transaction->result_desc) {
            $status .= "\n".$transaction->result_desc;
        }
        $sale = $transaction->sale_id
            ? ($transaction->invoice_no ?: '#'.$transaction->sale_id)
            : (in_array(strtolower($transaction->status ?? ''), ['paid', 'success'], true)
                ? __('payment.mpesa_transactions_not_linked') : '—');

        return [
            Carbon::parse($transaction->created_at)->format('d/m/Y H:i:s'),
            $transaction->location_name ?: __('payment.mpesa_transactions_unassigned'),
            strtoupper($transaction->source).' / '.ucfirst($transaction->payment_type ?: '—'),
            $transaction->payer_name ?: '—',
            $transaction->phone_number ?: '—',
            (float) $transaction->amount,
            $transaction->receipt ?: '—',
            $status,
            $sale,
        ];
    }

    public function columnFormats(): array
    {
        return ['F' => '#,##0.00'];
    }

    public function columnWidths(): array
    {
        return ['A' => 22, 'B' => 28, 'C' => 18, 'D' => 24, 'E' => 20, 'F' => 16, 'G' => 22, 'H' => 32, 'I' => 22];
    }

    public function styles(Worksheet $sheet)
    {
        $headerRow = count($this->filters) + 3;
        $sheet->mergeCells('A1:I1');
        $sheet->mergeCells('A2:I2');
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getRowDimension(2)->setRowHeight(24);
        for ($row = 3; $row < $headerRow; $row++) {
            $sheet->mergeCells('B'.$row.':I'.$row);
            $sheet->getRowDimension($row)->setRowHeight(21);
        }
        $sheet->getRowDimension($headerRow)->setRowHeight(32);
        $sheet->freezePane('A'.($headerRow + 1));
        if ($sheet->getHighestRow() > $headerRow) {
            $sheet->getStyle('H'.($headerRow + 1).':H'.$sheet->getHighestRow())
                ->getAlignment()->setWrapText(true);
        }

        return [
            'A1:I1' => [
                'font' => ['bold' => true, 'size' => 15, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF124D38']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            ],
            'A2:I2' => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF155E37']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE5F5EC']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
            ],
            'A3:A'.($headerRow - 1) => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF466354']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF1F7F3']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['argb' => 'FFDCE8E1']]],
            ],
            'B3:I'.($headerRow - 1) => [
                'font' => ['color' => ['argb' => 'FF233247']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['argb' => 'FFDCE8E1']]],
            ],
            'A'.$headerRow.':I'.$headerRow => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF16834B']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true, 'indent' => 1],
            ],
        ];
    }

    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
