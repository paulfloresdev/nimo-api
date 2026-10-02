<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;

class IncomeRelationsExport implements FromCollection, WithColumnWidths, WithEvents, WithHeadings, WithMapping
{
    protected $data;

    protected $alias;

    protected $month;

    protected $year;

    public function __construct(Collection $data, string $alias, int $month, int $year)
    {
        $this->data = $data;
        $this->alias = $alias;
        $this->month = $month;
        $this->year = $year;
    }

    public function collection()
    {
        return $this->data;
    }

    public function monthName()
    {
        $months = [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre',
        ];

        return $months[$this->month] ?? '';
    }

    public function headings(): array
    {
        return [
            ['Estado de cuenta'],
            [''],
            [''],
            [''],
            [''],
            ['Concepto', 'Monto', 'Fecha', 'Pago', 'Categoria', 'Tarjeta'],
        ];
    }

    public function map($relation): array
    {
        return [
            $relation->fromTransaction->concept,
            $relation->fromTransaction->amount,
            $relation->toTransaction && $relation->toTransaction->transaction_date
                ? Date::stringToExcel($relation->toTransaction->transaction_date)
                : null,
            $relation->fromTransaction && $relation->fromTransaction->transaction_date
                ? Date::stringToExcel($relation->fromTransaction->transaction_date)
                : null,
            optional($relation->toTransaction->category)->name,
            (optional($relation->toTransaction->card->bank)->name ?? '') . ' ' . (optional($relation->toTransaction->card)->numbers ?? ''),
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 36,
            'B' => 15,
            'C' => 15,
            'D' => 15,
            'E' => 20,
            'F' => 25,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $dataRowStart = 7;
                $lastRow = $this->data->count() + $dataRowStart - 1;
                $totalRow = $lastRow + 1;
                $full = $lastRow + 10;

                // Insertar imagen (favicon)
                $drawing = new Drawing;
                $drawing->setName('Logo');
                $drawing->setDescription('Logo');
                $drawing->setPath(public_path('storage/favicon.png'));
                $drawing->setHeight(36); // Ajusta el alto a 35px aprox.
                $drawing->setCoordinates('C1');
                $drawing->setOffsetX(2);
                $drawing->setOffsetY(2);
                $drawing->setWorksheet($sheet);
                $sheet->getRowDimension(1)->setRowHeight(30);
                $sheet->getRowDimension(2)->setRowHeight(12);
                $sheet->getRowDimension(3)->setRowHeight(24);
                $sheet->getRowDimension(4)->setRowHeight(24);
                $sheet->getRowDimension(5)->setRowHeight(12);
                $sheet->getRowDimension(6)->setRowHeight(24);

                for ($i = $dataRowStart; $i <= $full; $i++) {
                    $sheet->getRowDimension($i)->setRowHeight(21); // Ajuste del alto de las filas de datos
                }

                // Estilo encabezados (fila 2)
                $sheet->getStyle('A6:C6')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => '2563EB']],
                    'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
                    'borders' => [
                        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF000000']],
                    ],
                ]);
                $sheet->getStyle('D6:F6')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['argb' => '2259D3']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'CACDD5']],
                    'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
                    'borders' => [
                        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF000000']],
                    ],
                ]);

                // Formato moneda
                $sheet->getStyle("B{$dataRowStart}:B{$full}")
                    ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_CURRENCY_USD);

                // Formato fecha
                foreach (['C', 'D'] as $col) {
                    $sheet->getStyle("{$col}{$dataRowStart}:{$col}{$lastRow}")
                        ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DMMINUS);
                }

                // Bordes de la tabla
                $sheet->getStyle("A6:F{$lastRow}")
                    ->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));

                // Alternar color de filas
                for ($row = $dataRowStart; $row <= $lastRow; $row++) {
                    if ($row % 2 == 0) {
                        $sheet->getStyle("A{$row}:F{$row}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)
                            ->getStartColor()->setARGB('FFF0F0F0');
                    }
                }

                // Subtotal
                $sheet->setCellValue("A{$totalRow}", 'Subtotal:');
                $sheet->setCellValue("B{$totalRow}", "=SUM(B{$dataRowStart}:B{$lastRow})");

                $sheet->getStyle("A{$totalRow}:B{$totalRow}")->applyFromArray([
                    'font' => ['bold' => true],
                    'borders' => [
                        'top' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['argb' => 'FF000000']],
                    ],
                ]);

                // Título
                $sheet->mergeCells('A1:B1');
                $sheet->setCellValue('A1', 'Estado de cuenta');
                $sheet->getStyle('A1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FF000000']],
                    'alignment' => ['horizontal' => 'left', 'vertical' => 'bottom'],
                ]);

                $sheet->mergeCells('A3:C3');
                $sheet->mergeCells('A4:C4');
                $sheet->getStyle('A3:A4')->applyFromArray([
                    'font' => ['size' => 12, 'color' => ['argb' => 'FF000000']],
                    'alignment' => ['horizontal' => 'left', 'vertical' => 'center'],
                ]);

                $month = new RichText;
                $monthLabel = $month->createTextRun('Mes: ');
                $monthLabel->getFont()->setBold(true)->setSize(12)->getColor()->setARGB('FF000000');
                $monthValue = $month->createTextRun($this->monthName() . ' ' . $this->year);
                $monthValue->getFont()->setBold(false)->setSize(12)->getColor()->setARGB('FF000000');
                $sheet->setCellValue('A3', $month);

                $contact = new RichText;
                $contactLabel = $contact->createTextRun('Contacto: ');
                $contactLabel->getFont()->setBold(true)->setSize(12)->getColor()->setARGB('FF000000');
                $contactValue = $contact->createTextRun($this->alias);
                $contactValue->getFont()->setBold(false)->setSize(12)->getColor()->setARGB('FF000000');
                $sheet->setCellValue('A4', $contact);
            },
        ];
    }
}
