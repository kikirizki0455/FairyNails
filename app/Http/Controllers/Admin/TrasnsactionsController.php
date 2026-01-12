<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\UserController;
use App\Models\Transactions;
use App\Models\User;
use App\Models\Vouchers;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel; // ✅ Panggil Excel dari Maatwebsite
use App\Exports\TransactionsExport;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use App\Models\Product;
use App\Models\UserVouchers;
use Illuminate\Support\Facades\DB;

class TrasnsactionsController extends Controller
{
    public function transactions(Request $request)
{
    $query = Transactions::with(['user', 'userVoucher.voucher']);
   
    // Filter by payment status
    if ($request->filled('payment_status')) {
        $query->where('payment_status', $request->payment_status);
    }

    // Filter by date range
    if ($request->filled('date_from')) {
        $query->whereDate('created_at', '>=', $request->date_from);
    }

    if ($request->filled('date_to')) {
        $query->whereDate('created_at', '<=', $request->date_to);
    }

    $transactions = $query->latest()->paginate(50);
    
    return view('admin.transactions.transactions', compact('transactions'));
}
    

    /**
     * Display the specified transaction.
     */
    public function show(Transactions $transaction)
{
    // Load relationship yang sesuai
    $query = Transactions::with(['user', 'userVoucher.voucher']);
    // atau relasi yang sesuai
    // Hitung subtotal dari semua item dalam transaksi
    $subtotal = $transaction->transactionDetails->sum('subtotal');
    
     
     // Ambil nilai diskon dari voucher (jika ada)
     $voucherDiscount = $transaction->userVoucher?->voucher?->value ?? 0;
     $voucherType = $transaction->userVoucher?->voucher?->type ?? '-';
     $voucherName = $transaction->userVoucher?->voucher?->name ?? '-';
     $voucherDiscountAmount = ($subtotal * $voucherDiscount) / 100;
     
    
    
     //  diskon sesuai level pengguna
    // //  $userDiscount = $transaction->user->getDiscountLevel();
    //  $level = $userDiscount['level'];
    //  $xpDiscount = $userDiscount['discount'];
    //  $xpDiscountAmount = ($subtotal * $xpDiscount) / 100;
     
    //  tambahkan jumlah diskon berdasarkan voucher dan level 

    //  $totalDiscountAmount = $voucherDiscountAmount + $xpDiscountAmount;
     $totalDiscountAmount = $voucherDiscountAmount ;
     
     // Hitung jumlah diskon (berapa yang dipotong)
     $discountAmount = ($subtotal * $voucherDiscount) / 100;
     $totalAmount = $transaction->total_amount;

     // Hitung total setelah diskon
     $totalAfterDiscount = $subtotal - $totalDiscountAmount;
     $totalItems = $transaction->transactionDetails->sum('quantity');
    // Calculate subtotal
    $subtotal = $transaction->transactionDetails->sum('subtotal');
    $transactions = $query->latest()->paginate(10);
   

    return view('admin.transactions.bill', compact(
        'transaction',
        'subtotal',
        'discountAmount',
        'totalAfterDiscount',
        'transactions',
        'totalDiscountAmount',
        // 'voucherDiscountAmount',
        // 'xpDiscountAmount',
        // 'level',
        'voucherType',
        'voucherName',
        // 'xpDiscount',
        'totalItems',
        'totalAmount'
        ));
}

// function store 
public function store(Request $request)
{
    $cart = session('admin_cart', []);
    if (empty($cart)) {
        return redirect()->back()->with('error', 'Keranjang kosong');
    }

    // Ambil data dari request
    $userId = $request->user_id;
    $voucherId = $request->voucher_id;
    $subtotal = $request->subtotal;
    $discount = $request->discount;
    $finalTotal = $request->final_total;

    // Default values
    $points = 0;
    $xp = 0;

    // Cek apakah voucher digunakan dan tipenya "free_service"
    $isFreeService = false;
    if ($voucherId) {
        $voucher = Vouchers::find($voucherId);
        if ($voucher && $voucher->type === 'free_service') {
            $isFreeService = true;
        }
    }

    // Jika bukan free_service, hitung point dan xp
    if (!$isFreeService) {
        $points = floor($finalTotal / 10000); // Setiap 10rb dapat 1 poin
        $xp = floor($finalTotal / 10000) * 100; // Setiap 10rb dapat 100 XP
    }

    // Simpan transaksi
    $transaction = Transactions::create([
        'invoice_number' => 'INV-' . time(),
        'user_id' => $userId,
        'voucher_id' => $voucherId,
        'discount_amount' => $discount,
        'total_amount' => $finalTotal,
        'points_earned' => $points,
        'xp_earned' => $xp,
    ]);
    
    // Update payment status
    $transaction->payment_status = 'process';
    $transaction->save(); // <- WAJIB dipanggil biar update masuk ke DB
    
    // Simpan detail transaksi
    foreach ($cart as $item) {
        $price = $isFreeService ? 0 : $item['price'];
        $subtotalItem = $price * $item['quantity'];

        $transaction->transactionDetails()->create([
            'product_id' => $item['product_id'],
            'price' => $price,
            'quantity' => $item['quantity'],
            'subtotal' => $subtotalItem,
        ]);
    }

    // Clear cart setelah transaksi
    session()->forget('admin_cart');

    return redirect()->route('admin.transactions.show', $transaction->id)
        ->with('success', 'Transaksi berhasil dibuat!');
}



    /**
     * Update the specified transaction status.
     */
    

public function updateStatus(Request $request, Transactions $transaction)
{
    $request->validate([
        'status' => 'required|in:pending,completed,cancelled,process',
    ]);

    // Update status transaksi
    $transaction->payment_status = $request->status;
    $transaction->save();

    // Jika transaksi selesai, tambahkan XP dan Points ke user
    if ($request->status === 'completed') {
        $user = $transaction->user;

        if ($user) {
            // Tambahkan XP user
            $xpEarned = $transaction->xp_earned;
            $user->exp += $xpEarned;
            $user->save();

            // Update level user dari XP
            $user->updateLevelFromXP();

            // Tambahkan Points ke user
            $pointsEarned = $transaction->points_earned;
            $user->points += $pointsEarned;
            $user->save();
        }

        // Tandai user_voucher sebagai sudah digunakan
        if ($transaction->voucher_id && $transaction->user_id) {
            DB::table('user_vouchers')
                ->where('user_id', $transaction->user_id)
                ->where('voucher_id', $transaction->voucher_id)
                ->where('is_used', 0)
                ->limit(1) // untuk jaga-jaga biar nggak lebih dari satu
                ->update(['is_used' => 1]);
        }
    }

    return redirect()->route('admin.transactions.show', $transaction)
        ->with('success', 'Status transaksi berhasil diperbarui.');
}


    
        /**
     * Print the transaction receipt.
     */
     public function updateTotal(Request $request, Transactions $transaction)
     {
         $request->validate([
             'total_amount' => 'required|numeric|min:0',
         ]);
     
         // Hapus titik (.) dari format angka dan ubah ke float
         $totalAmount = str_replace('.', '', $request->total_amount);
         $totalAmount = floatval(str_replace(',', '.', $totalAmount)); // Jika ada koma sebagai desimal
     
         // Update kolom total_amount di database
         $transaction->update(['total_amount' => $totalAmount]);
     
         return redirect()->back()->with('success', 'Total transaksi berhasil diperbarui.');
     }
     
     public function applyDiscount($userId, $totalPrice)
{
    $user = User::find($userId);

    $discount = 0;

    if ($user->level == 'silver') {
        $discount = 0.03; // 3%
    } elseif ($user->level == 'gold') {
        $discount = 0.05; // 5%
    } elseif ($user->level == 'platinum') {
        $discount = 0.08; // 8%
    }

    $finalPrice = $totalPrice - ($totalPrice * $discount);

    return $finalPrice;
}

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



public function create() {
    $products = Product::all();

    // Ambil transaksi terakhir
    $lastTransaction = Transactions::latest('id')->first();
    $nextId = $lastTransaction ? $lastTransaction->id + 1 : 1;

    // Format ID Transaksi
    $customTransactionId = 'TRX-' . str_pad($nextId, 3, '0', STR_PAD_LEFT);

    return view('admin.transactions.create', compact('products', 'customTransactionId'));
}




public function addToCart(Request $request)
{
    $product = Product::findOrFail($request->product_id);
    $cart = session()->get('admin_cart', []);
   
    if(isset($cart[$product->id])) {
        $cart[$product->id]['quantity'] += $request->quantity;
    } else {
        $cart[$product->id] = [
            "product_id" => $product->id,        
            "name" => $product->name,
            "quantity" => $request->quantity,
            "price" => $product->price,
        ];
    }

    session()->put('admin_cart', $cart);
    return redirect()->back()->with('success', 'Produk ditambahkan ke keranjang');
}

public function checkout(Request $request)
{
   
    $request->validate([
        'user_id' => 'required|exists:users,id',
        'voucher_id' => 'nullable|exists:user_vouchers,id'
    ]);

    $cart = session('admin_cart', []);
    if (empty($cart)) {
        return redirect()->back()->with('error', 'Keranjang kosong, tidak bisa melakukan checkout.');
    }
    
    $user = User::find($request->user_id);
    
    // Hitung subtotal
    $subtotal = 0;
    foreach ($cart as $item) {
        $subtotal += $item['price'] * $item['quantity'];
    }

    // Proses voucher jika ada
    $voucherDiscount = 0;
    if ($request->voucher_id) {
        $userVoucher = UserVouchers::with('voucher')
            ->where('id', $request->voucher_id)
            ->where('user_id', $request->user_id)
            ->where('is_used', 0)
            ->first();

        if ($userVoucher) {
            if ($userVoucher->voucher->type === 'percentage_discount') {
                $voucherDiscount = ($subtotal * $userVoucher->voucher->value) / 100;
            } elseif ($userVoucher->voucher->type === 'free_service') {
                $voucherDiscount = $subtotal;
            }
        }
    }

    $totalAmount = $subtotal - $voucherDiscount;
    
    // Hitung points dan exp
    $points = intval($totalAmount / 10000);
    $exp = floor($totalAmount / 10000) * 100;

    // Buat transaksi
    $transaction = Transactions::create([
        'user_id' => $request->user_id,
        'total_amount' => $totalAmount,
        'points_earned' => $points,
        'xp_earned' => $exp,
        'voucher_id' => $request->voucher_id,
        'discount_amount' => $voucherDiscount,
        'payment_status' => 'completed'
    ]);

    // Simpan detail transaksi
    foreach ($cart as $item) {
        $transaction->transactionDetails()->create([
            'product_id' => $item['id'],
            'quantity' => $item['quantity'],
            'price' => $item['price'],
            'subtotal' => $item['price'] * $item['quantity']
        ]);
    }

    // Update status voucher jika digunakan
    if ($request->voucher_id && $userVoucher) {
        $userVoucher->is_used = 1;
        $userVoucher->save();
    }

    // Bersihkan keranjang
    session()->forget('admin_cart');

    return redirect()->route('admin.transactions.show', $transaction->id)
        ->with('success', 'Transaksi berhasil dibuat');
}

public function removeFromCart(Request $request)
{
    $cart = session()->get('admin_cart', []);
    $cartId = $request->input('cart_id');

    if (isset($cart[$cartId])) {
        unset($cart[$cartId]);
        session()->put('admin_cart', $cart);
        return redirect()->back()->with('success', 'Item berhasil dihapus dari keranjang');
    }

    return redirect()->back()->with('error', 'Item tidak ditemukan');
}

public function clearCart()
{
    session()->forget('admin_cart');
    return redirect()->back()->with('success', 'Keranjang berhasil dikosongkan');
}

public function getUserVouchers($userId)
{
    $userVouchers = UserVouchers::where('user_id', $userId)
        ->where('is_used', 0)
        ->whereDate('expire_date', '>=', now())
        ->with(['voucher' => function($query) {
            $query->select('id', 'name', 'type', 'value', 'minimum_transaction');
        }])
        ->get()
        ->map(function ($userVoucher) {
            if ($userVoucher->voucher) {
                return [
                    'id' => $userVoucher->voucher_id, // Menggunakan voucher_id karena ini yang akan digunakan di transaksi
                    'name' => $userVoucher->voucher->name,
                    'type' => $userVoucher->voucher->type,
                    'value' => $userVoucher->voucher->value,
                    'minimum_transaction' => $userVoucher->voucher->minimum_transaction
                ];
            }
        })
        ->filter(); // Menghapus nilai null jika ada voucher yang tidak ditemukan

    return response()->json($userVouchers);
}

}



