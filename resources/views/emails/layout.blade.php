{{-- Moldura de todo e-mail do Rumo (ADR-020): texto simples, uma cor, sem imagem. --}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('titulo', 'Rumo')</title>
</head>
<body style="margin:0;padding:0;background:#fafaf9;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafaf9;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;padding:32px;">
                    <tr>
                        <td style="font-size:20px;font-weight:700;color:#c2410c;padding-bottom:24px;">Rumo</td>
                    </tr>
                    <tr>
                        <td style="font-size:15px;line-height:1.6;">
                            @yield('conteudo')
                        </td>
                    </tr>
                    <tr>
                        <td style="font-size:12px;line-height:1.5;color:#78716c;padding-top:32px;">
                            Direção clara, vida leve.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
