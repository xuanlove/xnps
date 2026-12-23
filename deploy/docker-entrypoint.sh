#!/bin/sh
#
# xnps 容器入口（I3）：用环境变量覆盖最常用的 conf 项后启动。
# 其余配置请挂载/编辑 /conf/nps.conf（持久化卷）。
#
# auth_key 安全策略（C1/C2）：禁止空值/已知默认弱值；未显式提供时自动生成随机密钥，
# 写入 /conf/.auth_key（0644）供 compose init 容器读取并完成纳管。

set -e

CONF=/conf/nps.conf
AUTH_FILE=/conf/.auth_key
WEB_FILE=/conf/.web_password

is_weak_key() {
    case "$(printf '%s' "$1" | tr 'A-Z' 'a-z')" in
        test|test-auth-key|123|123456|12345678|1234567890|1234567812345678|password|changeme|admin|admin123|admin12345|xnps-docker-dev-key|xnps-docker-admin)
            return 0 ;;
        *) return 1 ;;
    esac
}

GENERATED=0
if [ -n "${NPS_AUTH_KEY:-}" ]; then
    AUTH_KEY="$NPS_AUTH_KEY"
elif [ -f "$AUTH_FILE" ] && [ -s "$AUTH_FILE" ]; then
    AUTH_KEY=$(cat "$AUTH_FILE")
else
    AUTH_KEY=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
    GENERATED=1
fi

# 校验长度/弱值/字符集（避免 sed 注入与配置换行）
if [ "${#AUTH_KEY}" -lt 16 ] || is_weak_key "$AUTH_KEY"; then
    echo "NPS_AUTH_KEY is too short (<16) or a known weak value; generate one with: openssl rand -hex 24" >&2
    exit 1
fi
case "$AUTH_KEY" in
    *[!A-Za-z0-9._~-]*)
        echo "NPS_AUTH_KEY contains unsupported characters (use letters, digits, . _ ~ -)" >&2
        exit 1 ;;
esac

if [ "$GENERATED" = 1 ]; then
    printf '%s' "$AUTH_KEY" > "$AUTH_FILE"
    chmod 644 "$AUTH_FILE"
fi

WEB_GENERATED=0
if [ -n "${NPS_WEB_PASSWORD:-}" ]; then
    WEB_PASSWORD="$NPS_WEB_PASSWORD"
elif [ -f "$WEB_FILE" ] && [ -s "$WEB_FILE" ]; then
    WEB_PASSWORD=$(cat "$WEB_FILE")
else
    WEB_PASSWORD=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
    WEB_GENERATED=1
fi
if [ "${#WEB_PASSWORD}" -lt 8 ] || is_weak_key "$WEB_PASSWORD"; then
    echo "NPS_WEB_PASSWORD is too short (<8) or a known weak value" >&2
    exit 1
fi
case "$WEB_PASSWORD" in
    *[!A-Za-z0-9._~-]*)
        echo "NPS_WEB_PASSWORD contains unsupported characters (use letters, digits, . _ ~ -)" >&2
        exit 1 ;;
esac
if [ "$WEB_GENERATED" = 1 ]; then
    printf '%s' "$WEB_PASSWORD" > "$WEB_FILE"
    chmod 644 "$WEB_FILE"
    echo "NPS_WEB_PASSWORD not set; generated nps web login password: ${WEB_PASSWORD}" >&2
fi

if [ -f "$CONF" ]; then
    # 兼容默认模板中的注释行 #auth_key= 与带空格的 auth_key = xxx
    if grep -qE '^#?auth_key *=.*' "$CONF"; then
        sed -i "s|^#\{0,1\}auth_key *=.*|auth_key=${AUTH_KEY}|" "$CONF"
    else
        printf '\nauth_key=%s\n' "$AUTH_KEY" >> "$CONF"
    fi
    if grep -qE '^#?web_password *=.*' "$CONF"; then
        sed -i "s|^#\{0,1\}web_password *=.*|web_password=${WEB_PASSWORD}|" "$CONF"
    else
        printf '\nweb_password=%s\n' "$WEB_PASSWORD" >> "$CONF"
    fi
    if [ -n "${NPS_UPGRADE_SIGN_KEY:-}" ]; then
        case "$NPS_UPGRADE_SIGN_KEY" in
            *[!A-Za-z0-9._~-]*)
                echo "NPS_UPGRADE_SIGN_KEY contains unsupported characters (use letters, digits, . _ ~ -)" >&2
                exit 1 ;;
        esac
        if [ "${#NPS_UPGRADE_SIGN_KEY}" -lt 16 ]; then
            echo "NPS_UPGRADE_SIGN_KEY is too short (<16)" >&2
            exit 1
        fi
        if grep -qE '^#?upgrade_sign_key *=.*' "$CONF"; then
            sed -i "s|^#\{0,1\}upgrade_sign_key *=.*|upgrade_sign_key=${NPS_UPGRADE_SIGN_KEY}|" "$CONF"
        else
            printf '\nupgrade_sign_key=%s\n' "$NPS_UPGRADE_SIGN_KEY" >> "$CONF"
        fi
    fi
    if [ -n "${NPS_WEB_PORT:-}" ]; then
        sed -i "s|^web_port *=.*|web_port = ${NPS_WEB_PORT}|" "$CONF"
    fi
fi

exec /xnps "$@"
