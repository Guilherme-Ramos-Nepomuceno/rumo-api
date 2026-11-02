<?php

namespace App\Http\Controllers;

use DateTimeZone;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Fuso horário do usuário, enviado pelo front no header X-Timezone (ex.:
     * "America/Sao_Paulo"). As datas ficam em UTC no banco; o fuso só decide
     * a que dia cada conclusão pertence nos filtros e nas estatísticas.
     */
    protected function userTimezone(Request $request): string
    {
        $timezone = $request->header('X-Timezone');

        if ($timezone && in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            return $timezone;
        }

        return config('app.user_timezone');
    }
}
