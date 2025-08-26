<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\Transactions;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class TransactionExportController extends Controller
{
    public function export(Request $request)
    {
        // Validasi input transaksi yang dipilih
        $selectedTransactions = $request->input('selected_transactions', []);
        
        // Query transaksi yang dipilih
        $transactions = $selectedTransactions 
            ? Transactions::with('user', 'userVoucher.voucher')->whereIn('id', $selectedTransactions)->get()
            : Transactions::with('user', 'userVoucher.voucher')->get();

        // Buat spreadsheet baru
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Tambahkan header dengan styling
        $headers = [
            'ID',
            'Nomor Invoice', 
            'Pelanggan', 
            'Total', 
            'Voucher', 
            'Point', 
            'Status Pembayaran', 
            'Tanggal'
        ];
        
        // Cara Modern dengan Named Ranges
        $sheet->fromArray($headers, null, 'A1');

        // Styling header
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->getStyle('A1:H1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB('DDDDDDDD');

        // Tulis data transaksi
        $data = $transactions->map(function($transaction) {
            return [
                $transaction->id,
                $transaction->invoice_number,
                $transaction->user?->name ?? 'N/A',
                $transaction->total_amount,
                ucfirst(str_replace('_', ' ', $transaction->userVoucher?->voucher?->type ?? 'Tanpa Voucher')),
                $transaction->points_earned,
                ucfirst($transaction->payment_status),
                $transaction->created_at->format('d M Y H:i')
            ];
        })->toArray();

        // Tambahkan data ke spreadsheet mulai dari baris ke-2
        $sheet->fromArray($data, null, 'A2');

        // Auto-size kolom
        foreach (range('A', 'H') as $columnID) {
            $sheet->getColumnDimension($columnID)->setAutoSize(true);
        }

        // Simpan file
        $filename = 'Laporan_Transaksi_' . now()->format('YmdHis') . '.xlsx';
        $filepath = storage_path('app/exports/' . $filename);
        
        // Pastikan direktori ada
        if (!file_exists(storage_path('app/exports'))) {
            mkdir(storage_path('app/exports'), 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($filepath);

        // Download file
        return response()->download($filepath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}