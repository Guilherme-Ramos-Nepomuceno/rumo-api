<?php

namespace App\Support;

/**
 * Regras de senha forte, compartilhadas entre cadastro e troca de senha.
 */
class PasswordRules
{
    public static function rules(): array
    {
        return [
            'required',
            'string',
            'min:12',
            'max:255',
            'regex:/[A-Z]/',
            'regex:/[a-z]/',
            'regex:/[0-9]/',
            'regex:/[!@#$%^&*]/',
        ];
    }

    public static function messages(string $field = 'password'): array
    {
        return [
            "{$field}.required" => 'Informe uma senha.',
            "{$field}.min" => 'A senha deve ter pelo menos 12 caracteres.',
            "{$field}.regex" => 'A senha deve ter letra maiúscula, minúscula, número e caractere especial (!@#$%^&*).',
            "{$field}.confirmed" => 'A confirmação da senha não confere.',
        ];
    }
}
