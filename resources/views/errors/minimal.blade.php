<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title', 'Erro') — Sistema de Monitoria</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            background: #f5f5f5;
            color: #1f1f1f;
        }
        .erro-topo {
            background: #fff;
            border-top: 4px solid #1094ab;
            padding: 16px 24px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
        }
        .erro-topo strong { font-size: 18px; }
        main {
            flex: 1;
            width: 100%;
            max-width: 720px;
            margin: 0 auto;
            padding: 48px 24px;
        }
        .erro-card {
            background: #fff;
            border-radius: 6px;
            padding: 32px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, .12);
        }
        .erro-codigo {
            margin: 0 0 8px;
            font-size: 56px;
            line-height: 1;
            color: #1094ab;
        }
        h1 { margin: 0 0 16px; font-size: 24px; }
        p { line-height: 1.6; }
        a.botao {
            display: inline-block;
            margin-top: 16px;
            padding: 10px 18px;
            border: 1px solid #212529;
            border-radius: 4px;
            color: #212529;
            text-decoration: none;
        }
        a.botao:focus-visible { outline: 3px solid #1094ab; outline-offset: 2px; }
        footer {
            padding: 16px 24px;
            text-align: center;
            font-size: 13px;
            color: #555;
        }
    </style>
</head>
<body>
    <header class="erro-topo">
        <strong>Sistema de Monitoria — IME/USP</strong>
    </header>

    <main id="main-content">
        <div class="erro-card">
            <p class="erro-codigo" aria-hidden="true">@yield('code', 'Erro')</p>
            <h1>@yield('title', 'Não foi possível concluir a operação')</h1>
            <div>@yield('message')</div>
            <a class="botao" href="{{ url('/') }}">Voltar para a página inicial</a>
        </div>
    </main>

    <footer>
        Se o problema persistir, contate a Seção de Monitoria: monitoria@ime.usp.br
    </footer>
</body>
</html>
