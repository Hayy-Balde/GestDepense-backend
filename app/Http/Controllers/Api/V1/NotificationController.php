<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

// use App\Models\Notification;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        // La liste est bornée : un compte qui cumule les notifications finit
        // sinon par charger l'intégralité de sa table à chaque ouverture.
        $limit = (int) min(max($request->query('limit', 20), 1), 100);

        $notifications = $request->user()->notifications()
            ->latest()
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $notifications,
            // Compteur calculé séparément de la liste : le borner avec elle
            // afficherait un badge faux dès que l'utilisateur a plus de
            // notifications non lues que la page renvoyée.
            'unread_count' => $request->user()->notifications()->unread()->count(),
        ]);
    }

    public function read(Request $request, $id)
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return response()->json(['message' => 'Marked as read']);
    }
}
