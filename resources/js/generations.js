const POLL_DELAYS = [2000, 3000, 5000];

const statusLabel = {
    gerando: 'Documento em geração. Aguarde o link de download.',
    pronto: 'Documento pronto para download.',
    erro: 'Não foi possível gerar o documento.',
};

function renderStatus(target, payload) {
    if (!target) {
        return;
    }

    target.replaceChildren();

    const state = payload.state || payload.estado || 'gerando';
    const box = document.createElement('div');
    box.className = state === 'erro' ? 'alert alert-danger' : 'alert alert-info';

    const message = document.createElement('p');
    message.className = 'mb-2';
    message.textContent = payload.message || statusLabel[state] || statusLabel.gerando;
    box.appendChild(message);

    if (state === 'pronto' && payload.download_url) {
        const link = document.createElement('a');
        link.href = payload.download_url;
        link.className = 'btn btn-outline-primary btn-sm';
        link.textContent = 'Baixar documento';
        box.appendChild(link);
    }

    target.appendChild(box);
}

function schedulePoll(target, payload, attempt) {
    if (!payload.status_url || payload.state === 'pronto' || payload.state === 'erro') {
        return;
    }

    const delay = POLL_DELAYS[Math.min(attempt, POLL_DELAYS.length - 1)];

    window.setTimeout(async function () {
        try {
            const response = await fetch(payload.status_url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            const data = await response.json();
            renderStatus(target, data);
            schedulePoll(target, data, attempt + 1);
        } catch (error) {
            renderStatus(target, {
                state: 'erro',
                message: 'Não foi possível acompanhar a geração. Recarregue a página e tente novamente.',
            });
        }
    }, delay);
}

async function submitGeneration(form) {
    const target = document.querySelector(form.dataset.generationTarget);
    const button = form.querySelector('button[type="submit"]');
    const token = form.querySelector('input[name="_token"]');

    if (button) {
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
    }

    renderStatus(target, { state: 'gerando', message: 'Solicitando a geração do documento…' });

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-CSRF-TOKEN': token.value } : {}),
            },
            credentials: 'same-origin',
            body: new URLSearchParams(new FormData(form)),
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok) {
            const validationMessage = data.errors
                ? Object.values(data.errors).flat().join(' ')
                : null;

            throw new Error(validationMessage || data.message || 'Não foi possível gerar o documento.');
        }

        renderStatus(target, data);
        schedulePoll(target, data, 0);
    } catch (error) {
        renderStatus(target, { state: 'erro', message: error.message });
    } finally {
        if (button) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
    }
}

function init() {
    document.querySelectorAll('form[data-async-generation]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitGeneration(form);
        });
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}
