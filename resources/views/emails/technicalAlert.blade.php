<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f1f1f; line-height: 1.5;">
    <h1 style="font-size: 18px; margin: 0 0 12px;">{{ $title }}</h1>

    <p style="margin: 0 0 12px;">
        Alerta automático do Sistema de Monitoria em {{ $generatedAt }}.
    </p>

    @if (! empty($details))
        <table aria-label="Tabela: Dados" cellpadding="6" cellspacing="0" border="0" style="border-collapse: collapse; width: 100%;">
            @foreach ($details as $key => $value)
                <thead>
                <tr>
                    <th scope="col" align="left" style="border-bottom: 1px solid #ddd; width: 28%;">{{ $key }}</th>
                    <td style="border-bottom: 1px solid #ddd;">{{ is_scalar($value) || $value === null ? $value : json_encode($value) }}</td>
                </tr>
            @endforeach
        </thead>
</table>
    @endif

    <p style="margin: 16px 0 0; font-size: 12px; color: #555;">
        Identificador de correlação: {{ $correlationId ?? 'não disponível' }}.
        Consulte o guia de diagnóstico em <code>docs/deploy/README.md</code>.
        Este e-mail não contém dados pessoais nem SQL.
    </p>
</body>
</html>
