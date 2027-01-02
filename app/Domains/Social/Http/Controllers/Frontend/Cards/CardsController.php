<?php

namespace App\Domains\Social\Http\Controllers\Frontend\Cards;

use App\Domains\Social\Models\Cards;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;

/**
 * Class CardsController.
 */
class CardsController extends Controller
{
    /**
     * @return \Illuminate\View\View
     */
    public function index()
    {
        return view('frontend.social.index');
    }

    /**
     * @return \Illuminate\View\View
     */
    public function review()
    {
        return view('frontend.social.review');
    }

    /**
     * @return \Illuminate\View\View
     */
    public function create()
    {
        return view('frontend.social.create');
    }

    /**
     * @param Cards $id
     *
     * @return \Illuminate\View\View
     */
    public function show(Cards $id)
    {
        return view('frontend.social.show')
            ->with('cards', $id);
    }

    public function media(int $id, string $file)
    {
        // Never serve files by request path. Re-read the current, unrestricted row on every fetch.
        $card = Cards::publish()->find($id);
        $path = $card?->displayImagePath() ?? '';
        abort_unless(preg_match('~^private/cards/(custom|images)/[a-zA-Z0-9]+\.(png|jpe?g|gif)$~D', $path)
            && basename($path) === $file && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function redirect()
    {
        return redirect()->route('frontend.social.cards.publish.article');
    }

    /**
     * @return \Illuminate\View\View
     */
    public function article()
    {
        return view('frontend.social.publish.article');
    }

    /**
     * @return \Illuminate\View\View
     */
    public function picture()
    {
        return view('frontend.social.publish.picture');
    }
}
