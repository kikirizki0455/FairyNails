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