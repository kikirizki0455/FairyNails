<div class="bg-white rounded-lg shadow-sm p-4 md:p-6 sticky top-20 mt-6">
    <h2 class="text-lg font-semibold mb-4">Ringkasan Pembayaran</h2>

    <div class="space-y-3 mb-4">
        <div class="flex justify-between">
            <span>Subtotal ({{ $totalItem }} items)</span>

            <span>Rp {{ number_format($subtotal, 0, ',', '.') }}</span>


        </div>

        <div
            class="flex justify-between {{ in_array($level, ['bronze', 'silver', 'gold', 'platinum']) ? 'text-green-600' : 'text-black' }}">
            <span>Discount Level ({{ $level }})</span>
            <span>- Rp {{ number_format($xpDiscountAmount, 0) }}</span>
        </div>

        <div class="flex justify-between text-green-600">
            <span>Diskon Voucher</span>
            <span>- Rp {{ number_format($transaction->discount_amount, 0, ',', '.') }}</span>
        </div>
    </div>

    <div class="mb-6 space-y-3">
        <h3 class="font-medium mb-2">Discount</h3>

        <div class="border rounded-lg p-3 flex justify-between bg-gray-50">
            <span>Voucher</span>
            <span>{{ $voucherName }}</span>
        </div>

        <div class="border rounded-lg p-3 flex justify-between bg-gray-50">
            <span>Tipe Voucher</span>
            <span>{{ $voucherType == 'percentage_discount' ? 'Diskon Voucher' : 'Layanan Gratis' }}</span>
        </div>

        <div class="border rounded-lg p-3 flex justify-between bg-gray-50">
            <span>Level discount ({{ $level }})</span>
            <span>{{ $xpDiscount ?? '0' }}%</span>
        </div>
    </div>

    <div class="border-t pt-4 mb-6">
        <div class="flex justify-between font-bold text-lg">
            <span>Total</span>
            <span>Rp {{ number_format($transaction->total_amount, 0, ',', '.') }}</span>
        </div>
    </div>

    @if ($transaction->payment_status == 'pending' || $transaction->payment_status == 'processing')
        <a href="{{ route('user.pay', $transaction->id) }}"
            class="block w-full bg-pink-500 hover:bg-pink-600 text-white py-3 rounded-lg text-center font-semibold transition">
            Bayar Sekarang
        </a>
    @else
        <p class="block w-full text-pink-500 py-3 text-center font-semibold">
            Terima Kasih Sudah Percaya Dengan Fairy Nails, Kami Tunggu Di Lain Waktu
        </p>
    @endif
</div>
