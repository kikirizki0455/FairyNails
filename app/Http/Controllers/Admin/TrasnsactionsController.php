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
        $query = Transactions::with(['user', 'voucher']);
    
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
        // Load relationship
        $transaction->load(['user', 'transactionDetails.product', 'voucher']);
        
        // Load voucher jika ada
        $voucher = $transaction->voucher;
        
        // Hitung subtotal dari semua item dalam transaksi (harga sebelum diskon)
        $subtotal = 0;
        $levelDiscount = 0;
        $voucherDiscount = 0;
        
        foreach ($transaction->transactionDetails as $detail) {
            $subtotal += $detail->price * $detail->quantity;
        }
        
        // Ambil data diskon dari transaction
        $totalDiscountAmount = $transaction->discount_amount ?? 0;
        $totalAmount = $transaction->total_amount;
        $totalItems = $transaction->transactionDetails->sum('quantity');
        
        // Untuk menampilkan di bill, gunakan data dari voucher yang sudah di-load
        $voucherDiscountAmount = $transaction->discount_amount ?? 0;
        $voucherType = $voucher?->type ?? null;
        $voucherName = $voucher?->name ?? '-';
        $voucherValue = $voucher?->value ?? 0;
        
        // Ambil informasi user level jika ada
        $userLevel = '-';
        $levelDiscountPercentage = 0;
        $levelDiscountAmount = 0;
        
        if ($transaction->user) {
            $discountInfo = $transaction->user->getDiscountLevel();
            $userLevel = $discountInfo['level'] ?? '-';
            $levelDiscountPercentage = $discountInfo['discount'] ?? 0;
            
            // Hitung diskon level dari subtotal
            if ($levelDiscountPercentage > 0) {
                $levelDiscountAmount = ($subtotal * $levelDiscountPercentage) / 100;
            }
        }
        
        // Hitung total setelah diskon
        $totalAfterDiscount = $subtotal - $totalDiscountAmount;

        return view('admin.transactions.bill', compact(
            'transaction',
            'subtotal',
            'totalDiscountAmount',
            'voucherDiscountAmount',
            'totalAfterDiscount',
            'voucherType',
            'voucherName',
            'voucherValue',
            'totalItems',
            'totalAmount',
            'userLevel',
            'levelDiscountPercentage',
            'levelDiscountAmount',
            'voucher'
        ));
    }

    /**
     * Store a new transaction
     */
   public function store(Request $request)
{
    $cart = session('admin_cart', []);
    if (empty($cart)) {
        return redirect()->back()->with('error', 'Keranjang kosong');
    }
    $userVoucher = null;
    // Ambil data dari request
    $userId = $request->user_id; // Bisa null jika transaksi umum
    $voucherId = $request->voucher_id;
    $subtotal = (float)$request->subtotal;
    $levelDiscount = 0;
    $voucherDiscount = 0;
   
    // Default values
    $points = 0;
    $xp = 0;
    $totalDiscount = 0;
    
    // Jika ada member, hitung diskon level
    if ($userId) {
        $user = User::find($userId);
        if ($user) {
            // Ambil diskon level dari method getDiscountLevel()
            $discountInfo = $user->getDiscountLevel();
            if ($discountInfo && $discountInfo['discount'] !== null) {
                // Hitung diskon level berdasarkan persentase
                $levelDiscount = ($subtotal * $discountInfo['discount']) / 100;
            }
        }
    }

    // Cek apakah voucher digunakan
    $isFreeService = false;
    $userVoucherId = null; // ✅ Simpan user_voucher ID untuk di-update nanti
    if ($voucherId && $userId) {
        $userVoucher = UserVouchers::where('user_id', $userId)
            ->where('voucher_id', $voucherId)
            ->where('is_used', 0)
            ->with('voucher')
            ->first();

        if ($userVoucher && $userVoucher->voucher) {
            $userVoucherId = $userVoucher->id; // ✅ Simpan user_vouchers.id
            $voucher = $userVoucher->voucher;
            
            // Hitung diskon voucher berdasarkan tipe voucher
            if ($voucher->type === 'free_service') {
                $isFreeService = true;
                // ✅ BUG FIX #1: Hitung free_service dari subtotal setelah diskon level
                $voucherDiscount = max(0, $subtotal - $levelDiscount);
            } elseif ($voucher->type === 'percentage_discount') {
                // ✅ BUG FIX #1: Hitung diskon voucher dari subtotal setelah diskon level
                $subtotalAfterLevelDiscount = max(0, $subtotal - $levelDiscount);
                
                // Cek apakah memenuhi minimum transaksi
                if ($subtotalAfterLevelDiscount >= $voucher->minimum_transaction) {
                    $voucherDiscount = ($subtotalAfterLevelDiscount * $voucher->value) / 100;
                }
            }
        }
    }

    // Total diskon = diskon level + diskon voucher
    $totalDiscount = $levelDiscount + $voucherDiscount;
    
    // Hitung total akhir: subtotal - total diskon
    $finalTotal = max(0, $subtotal - $totalDiscount);

    // Jika bukan free_service, hitung point dan xp (hanya untuk member)
    if (!$isFreeService && $userId) {
        $points = floor($finalTotal / 10000); // Setiap 10rb dapat 1 poin
        $xp = floor($finalTotal / 10000) * 100; // Setiap 10rb dapat 100 XP
    }
    $userVoucher = UserVouchers::where('user_id', $userId)
    ->where('voucher_id', $voucherId)
    ->where('is_used', false)
    ->first();
    // Simpan transaksi (user_id bisa null untuk transaksi umum)
    $transaction = Transactions::create([
        'invoice_number' => 'INV-' . time(),
        'user_id' => $userId ?? null, // Nullable untuk transaksi umum
        'voucher_id' => $userVoucher?->id, // Simpan voucher_id (bukan user_voucher id)
        'discount_amount' => $totalDiscount, // Total diskon (level + voucher)
        'total_amount' => $finalTotal,
        'points_earned' => $points,
        'xp_earned' => $xp,
    ]);
    
    // Update payment status
    $transaction->payment_status = 'process';
    $transaction->save();
    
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

    // ✅ BUG FIX #2: Mark voucher sebagai is_used langsung saat transaksi dibuat
    if ($userVoucherId) {
        UserVouchers::where('id', $userVoucherId)->update([
            'is_used' => 1
        ]);
    }
    if ($userVoucher) {
        $userVoucher->update([
            'is_used' => 1,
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
                    ->limit(1)
                    ->update(['is_used' => 1]);
            }
        }

        return redirect()->route('admin.transactions.show', $transaction)
            ->with('success', 'Status transaksi berhasil diperbarui.');
    }

    /**
     * Update total amount
     */
    public function updateTotal(Request $request, Transactions $transaction)
    {
        $request->validate([
            'total_amount' => 'required|numeric|min:0',
        ]);
    
        // Hapus titik (.) dari format angka dan ubah ke float
        $totalAmount = str_replace('.', '', $request->total_amount);
        $totalAmount = floatval(str_replace(',', '.', $totalAmount));
    
        // Update kolom total_amount di database
        $transaction->update(['total_amount' => $totalAmount]);
    
        return redirect()->back()->with('success', 'Total transaksi berhasil diperbarui.');
    }
     
    /**
     * Apply discount based on user level
     */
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

    /**
     * Export transactions to Excel
     */
    public function export(Request $request)
    {
        // Validasi input transaksi yang dipilih
        $selectedTransactions = $request->input('selected_transactions', []);
        
        // Query transaksi yang dipilih - ubah userVoucher ke voucher
        $transactions = $selectedTransactions 
            ? Transactions::with('user', 'voucher')->whereIn('id', $selectedTransactions)->get()
            : Transactions::with('user', 'voucher')->get();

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
                $transaction->voucher?->name ?? 'Tanpa Voucher',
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

    /**
     * Create transaction form
     */
    public function create() 
    {
        $products = Product::all();

        // Ambil transaksi terakhir
        $lastTransaction = Transactions::latest('id')->first();
        $nextId = $lastTransaction ? $lastTransaction->id + 1 : 1;

        // Format ID Transaksi
        $customTransactionId = 'TRX-' . str_pad($nextId, 3, '0', STR_PAD_LEFT);

        return view('admin.transactions.create', compact('products', 'customTransactionId'));
    }

    /**
     * Add product to cart
     */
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

    /**
     * Checkout process
     */
    public function checkout(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'voucher_id' => 'nullable|exists:vouchers,id'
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
        $voucherUsed = null;
        
        if ($request->voucher_id) {
            $userVoucher = UserVouchers::with('voucher')
                ->where('voucher_id', $request->voucher_id)
                ->where('user_id', $request->user_id)
                ->where('is_used', 0)
                ->first();

            if ($userVoucher && $userVoucher->voucher) {
                $voucherUsed = $userVoucher;
                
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
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'subtotal' => $item['price'] * $item['quantity']
            ]);
        }

        // Update status voucher jika digunakan
        if ($voucherUsed) {
            $voucherUsed->is_used = 1;
            $voucherUsed->save();
        }

        // Bersihkan keranjang
        session()->forget('admin_cart');

        return redirect()->route('admin.transactions.show', $transaction->id)
            ->with('success', 'Transaksi berhasil dibuat');
    }

    /**
     * Remove item from cart
     */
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

    /**
     * Clear cart
     */
    public function clearCart()
    {
        session()->forget('admin_cart');
        return redirect()->back()->with('success', 'Keranjang berhasil dikosongkan');
    }

    /**
     * Get user vouchers via AJAX
     * FIXED: Return voucher.id instead of user_voucher.id
     */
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
                        'id' => $userVoucher->voucher->id, // ✅ PERBAIKAN: Return voucher.id
                        'name' => $userVoucher->voucher->name,
                        'type' => $userVoucher->voucher->type,
                        'value' => $userVoucher->voucher->value,
                        'minimum_transaction' => $userVoucher->voucher->minimum_transaction
                    ];
                }
            })
            ->filter();

        return response()->json($userVouchers);
    }
}