#!/bin/sh
set -e

# =============================================================================
# Entrypoint do container rumo-api
# Roda otimizações do Laravel em runtime (precisa do .env montado)
# =============================================================================

echo "🚀 Iniciando rumo-api..."

# Limpa caches de bootstrap que podem vir montados via volumes (evita erro de Class not found)
if [ "${APP_ENV}" != "production" ]; then
    echo "🧹 Limpando caches de descoberta locais..."
    rm -f bootstrap/cache/packages.php bootstrap/cache/services.php bootstrap/cache/config.php
fi

# Gerenciamento Automático de APP_KEY (Blindado para AWS/Docker)
if [ -z "${APP_KEY}" ]; then
    if [ -f "storage/app_key.txt" ]; then
        echo "🔑 Usando APP_KEY persistente de storage/app_key.txt"
        export APP_KEY=$(cat storage/app_key.txt)
    else
        echo "⚠️  APP_KEY não definida — gerando chave automática..."
        # Gera a chave via PHP puro para não depender do Artisan neste momento
        NEW_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
        
        # Tenta salvar no storage para persistir entre restarts (já que storage é volume)
        echo "$NEW_KEY" > storage/app_key.txt 2>/dev/null || echo "ℹ️  Nota: Rodando com chave temporária (storage não permitiu escrita)."
        
        export APP_KEY="$NEW_KEY"
    fi
fi

# Aguarda o banco ficar disponível (tenta por até 30s)
echo "⏳ Aguardando banco de dados..."
until php artisan db:monitor --max=1 > /dev/null 2>&1; do
    sleep 2
done
echo "✅ Banco disponível."

# Roda migrations automaticamente
echo "🗄️  Rodando migrations..."
php artisan migrate --force --no-interaction

# Otimizações apenas em produção
if [ "${APP_ENV}" = "production" ]; then
    echo "⚡ Aplicando otimizações de produção..."
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
else
    echo "🔧 Modo desenvolvimento — limpando caches..."
    php artisan config:clear
    php artisan route:clear
    php artisan view:clear
fi

echo "✅ Container pronto. Iniciando PHP-FPM..."
exec "$@"
