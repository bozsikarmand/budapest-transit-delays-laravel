<?php

namespace App\Http\Controllers;

/** 7. oldal - Funkciok es keszultseg (statikus tartalom) */
class FeaturesController extends Controller
{
    public function __invoke()
    {
        return view('funkciok');
    }
}
