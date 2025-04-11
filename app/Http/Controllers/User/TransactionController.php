<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Transactions;
use App\Models\UserVouchers;
use App\Models\Vouchers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
  

    public function transactions(Request $request)
    {
        // Dapatkan user yang sedang login
        $user = Auth::user();
        
        $cartItems = session()->get('cart', []);
        $cartSubtotal = session()->get('subtotal', 0);
        
        // Ambil parameter filter payment_status (jika ada)
        $paymentStatus = $request->get('payment_status');
        
        // Inisialisasi query
        $query = Transactions::with(['user', 'voucher', 'transactionDetails'])
            ->where('user_id', $user->id) // Ambil transaksi berdasarkan user_id
            ->latest();
        
        // Terapkan filter payment_status jika ada
        if ($paymentStatus) {
            $query->where('payment_status', $paymentStatus);
            $activeTab = $paymentStatus; // Set tab aktif sesuai filter
        } else {
            $activeTab = 'semua'; // Set default tab
        }
        
        // Jalankan query dengan pagination
        $transactions = $query->paginate(10);
        
        // Pertahankan parameter filter saat paginasi
        $transactions->appends($request->query());
        
        return view('user.transactions.transactions', compact('transactions', 'activeTab'));
    }
    

    public function checkout(Request $request)
    {
        // Ambil data keranjang dari session
        $cart = session('cart', []);
        
        // Ambil data voucher dari session
        $selectedVoucherId = session('selectedVoucherId');
    
        // Hitung subtotal
        $subtotal = 0;
        foreach ($cart as $item) {
            $subtotal += $item['price'] * $item['quantity'];
        }
    
        // Inisialisasi diskon dan total
        $cartDiscount = 0;
        $cartTotal = $subtotal;
       
        // Ambil user_voucher_id dan tipe voucher dari database
        $userVoucherId = null;
        $voucherType = null;
    
        if ($selectedVoucherId) {
            $userVoucher = UserVouchers::where('voucher_id', $selectedVoucherId)
                ->where('user_id', Auth::id())
                ->where('is_used', 0)
                ->with('voucher') // Ambil data relasi ke vouchers
                ->first();
    
            if ($userVoucher) {
                $userVoucherId = $userVoucher->id;
                $voucherType = $userVoucher->voucher->type; // Ambil tipe dari tabel vouchers
            }
        }
      
        // Tentukan apakah voucher bertipe diskon atau layanan gratis
        if ($voucherType === 'percentage_discount') {
            $cartDiscount = $userVoucher->voucher->value; // Nilai diskon dalam persen
            $cartTotalDiscount = $subtotal * $cartDiscount / 100;
        } elseif ($voucherType === 'free_service') {
            $cartTotalDiscount = $subtotal;
             // Diskon penuh (100%)
        } else {
            // Jika tidak ada voucher
            $cartTotalDiscount = 0;
        }
        
        
        $total = $subtotal - $cartTotalDiscount;
        
        
        // Pastikan total tidak negatif
        $totalValue = max(0, $total);

        
        // Hitung poin dan exp hanya jika voucher bertipe diskon
        $points = 0;
        $exp = 0;
        if ($voucherType == 'percentage_discount') {
            $points = intval($totalValue / 10000); // 1 point per Rp10.000
            $exp = floor($totalValue / 10000) * 100; // 100 exp per Rp10.000
        }elseif($voucherType == null){
            $points = intval($totalValue / 10000); // 1 point per Rp10.000
            $exp = floor($totalValue / 10000) * 100; 
        } else {
            $points = 0;
            $exp = 0;
        }
        // Simpan data transaksi ke dalam tabel transactions
        $transaction = new Transactions();
        $transaction->user_id = Auth::id();
        $transaction->payment_status = 'pending';
        $transaction->total_amount = $totalValue;
        $transaction->xp_earned = $exp;
        $transaction->points_earned = $points;
        $transaction->voucher_id = $userVoucherId;
        $transaction->discount_amount = $cartTotalDiscount;


        $transaction->save();
    
        // Simpan detail transaksi ke dalam tabel transaction_details
        foreach ($cart as $item) {
            $transaction->transactionDetails()->create([
                'product_id' => $item['id'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'subtotal' => $item['price'] * $item['quantity'],
            ]);
        }
    
        // Tandai voucher sebagai digunakan jika digunakan
        if ($userVoucherId) {
            $userVoucher->is_used = 1;
            $userVoucher->save();
        }
    
        // Hapus data keranjang setelah transaksi disimpan
        session()->forget('cart');
        session()->forget('selectedVoucherId');
    
        // Simpan informasi exp dan points ke session
        session(['exp' => $exp, 'points' => $points]);
    
        // Redirect ke halaman detail transaksi
        return redirect()->route('user.transaction.detail', ['id' => $transaction->id]);
    }
    
    
    
    
    public function detail($id)
    {
        $transaction = Transactions::with(['transactionDetails', 'userVoucher.voucher'])->findOrFail($id);
        $firstDetail = $transaction->transactionDetails->first(); // Ambil elemen pertama

        if ($firstDetail) {
            $price = $firstDetail->price;
        } else {
            $price = 0; // Jika tidak ada data, kasih default 0
        }

        $subtotal = $transaction->transactionDetails->sum(function ($detail) {
            return $detail->price * $detail->quantity;
        });
        
        
        $totalItem = $transaction->transactionDetails->sum('quantity');
        
        // Ambil data voucher jika ada
        $voucher = $transaction->voucher_id;       
        $voucherType = $transaction->userVoucher->voucher->type??'-'; 
        $voucherName = $transaction->userVoucher->voucher->name??'-';
        $voucherDiscount = $transaction->discount_amount??'-';
        
        // Diskon dari level pengguna
        $userDiscount = $transaction->user->getDiscountLevel();
        $level = $userDiscount['level'];
        $xpDiscount = $userDiscount['discount'];
        $xpDiscountAmount = ($subtotal * $xpDiscount) / 100;
        // Total diskon dari voucher dan level pengguna dan voucher
        $totalAmount = $transaction->total_amount;
        $totalAfterDiscount = $subtotal - $xpDiscountAmount;
        $totalAmount = $totalAfterDiscount - $voucherDiscount; 


        return view('user.transactions.detail-transactions', compact(
            'transaction',
            'voucherDiscount',
            'xpDiscountAmount', 
            'totalAfterDiscount',
            'voucher',
            'totalItem',
            'level',
            'xpDiscount',
            'voucherType',
            'voucherName',
            'userDiscount',
            'firstDetail',
            'subtotal',
            'totalAmount'
        ));
    }
    

public function pay($id)
{
    $transaction = Transactions::with('transactionDetails')->findOrFail($id); // Ambil data transaksi dan detailnya
    $subtotal = $transaction->total_amount;
    // Ubah status menjadi 'proses'
    $transaction->payment_status = 'process';
    $transaction->save();

        return view('user.transactions.pay',
         compact(
            'transaction',
            'subtotal'
        ));
    }
  

}