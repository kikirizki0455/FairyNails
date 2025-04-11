<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function user()
    {
        // Ambil daftar level unik dari tabel users
        $levels = User::select('level')->distinct()->pluck('level')->toArray();
        
        // Query dasar
        $query = User::query();
        
        // Filter berdasarkan level jika parameter level ada
        if (request()->has('level') && request('level') != '') {
            $query->where('level', request('level'));
        }
        
        // Filter berdasarkan search jika parameter search ada
        if (request()->has('search') && request('search') != '') {
            $searchTerm = request('search');
            $query->where(function($q) use ($searchTerm) {
                $q->where('name', 'like', '%' . $searchTerm . '%')
                  ->orWhere('email', 'like', '%' . $searchTerm . '%')
                  ->orWhere('id', 'like', '%' . $searchTerm . '%');
            });
        }
        
        // Ambil data users sesuai filter
        $users = $query->latest()->paginate(10);
        
        return view('admin.member.member', compact('users', 'levels'));
    }
    public function updateUserExp($userId, $xpEarned)
{
    $user = User::find($userId);

    if (!$user) {
        return;
    }

    // Pastikan level user dalam format Title Case (Bronze, Silver, dst.)
    $user->level = ucfirst(strtolower($user->level));

    // Batasan XP untuk tiap level
    $levelThresholds = [
        'bronze' => [0, 1000],
            'silver' => [1001, 3000],
            'gold' => [3001, 7000],
            'platinum' => [7001, PHP_INT_MAX]// Tidak ada batas atas untuk Platinum
    ];

    // Tambah XP baru
    $user->exp += $xpEarned;

    // Cek apakah naik level
    foreach ($levelThresholds as $level => $threshold) {
        if ($user->exp >= $threshold) {
            $user->level = $level;
        } else {
            break; // Stop loop setelah menemukan level yang sesuai
        }
    }

    // Simpan perubahan
    $user->save();
}


public function edit(User $user)
{
    return response()->json($user);
}
 // Metode untuk memproses update data user
 public function update(Request $request, User $user)
 {
     $request->validate([
         'points' => 'required|numeric|min:0',
         'exp' => 'required|numeric|min:0',
         'level' => 'required|in:bronze,silver,gold,platinum',
     ]);

     // Update user dengan data baru
     $user->points = $request->points;
     $user->exp = $request->exp;
     $user->level = $request->level;
     $user->save();

     // Jika opsi otomatis update level berdasarkan exp diaktifkan, panggil metode updateLevel
     // $this->updateUserLevel($user);

     return redirect()->back()->with('success', 'Data member berhasil diperbarui.');
 }
 

    


}
