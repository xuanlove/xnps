package common

import (
	"errors"
	"fmt"
	"strings"
)

// MinAuthKeyLen auth_key 最小长度（字符数），与 Laravel 侧注册校验保持一致。
const MinAuthKeyLen = 16

// MinWebPasswordLen web 管理密码最小长度。
const MinWebPasswordLen = 8

// weakSecrets 已知默认/弱密钥（小写比较）：启动校验与签名校验都会拒绝。
var weakSecrets = map[string]bool{
	"test":                true,
	"test-auth-key":       true,
	"123":                 true,
	"123456":              true,
	"12345678":            true,
	"1234567890":          true,
	"1234567812345678":    true,
	"password":            true,
	"changeme":            true,
	"admin":               true,
	"admin123":            true,
	"admin12345":          true,
	"xnps-docker-dev-key": true,
	"xnps-docker-admin":   true,
}

// IsWeakSecret 判断是否为已知默认弱密钥。
func IsWeakSecret(key string) bool {
	return weakSecrets[strings.ToLower(strings.TrimSpace(key))]
}

// ValidateAuthKey 校验 nps.conf auth_key：非空、可见 ASCII（无空白/控制字符）、
// 长度 >= 16、且不是已知默认弱值。空/弱 auth_key 会让 /ext 签名可被伪造。
func ValidateAuthKey(key string) error {
	if key == "" {
		return errors.New("auth_key is empty")
	}
	if len(key) < MinAuthKeyLen {
		return fmt.Errorf("auth_key too short (need >= %d characters)", MinAuthKeyLen)
	}
	if strings.IndexFunc(key, func(r rune) bool { return r < 0x21 || r > 0x7e }) >= 0 {
		return errors.New("auth_key must contain only printable ASCII without whitespace")
	}
	seen := make(map[rune]struct{}, len(key))
	for _, r := range key {
		seen[r] = struct{}{}
	}
	if len(seen) < 8 {
		return errors.New("auth_key has too few distinct characters")
	}
	if IsWeakSecret(key) {
		return errors.New("auth_key is a known/default weak value")
	}
	return nil
}

// ValidateAuthCryptKey 校验旧版 /auth/getauthkey 的 AES 密钥：必须 16 字节且非默认弱值。
func ValidateAuthCryptKey(key string) error {
	if len(key) != 16 {
		return errors.New("auth_crypt_key must be exactly 16 bytes")
	}
	if IsWeakSecret(key) {
		return errors.New("auth_crypt_key is a known/default weak value")
	}
	return nil
}

// ValidateWebPassword 校验 web 管理登录密码。
// 显式同时清空 web_username/web_password 时允许（无认证模式，仅建议内网/代理后使用）；
// 否则密码必须 >=8 位、可见 ASCII、非默认弱值。
func ValidateWebPassword(username, password string) error {
	if username == "" && password == "" {
		return nil
	}
	if password == "" {
		return errors.New("web_password is empty")
	}
	if len(password) < MinWebPasswordLen {
		return fmt.Errorf("web_password too short (need >= %d characters)", MinWebPasswordLen)
	}
	if strings.IndexFunc(password, func(r rune) bool { return r < 0x21 || r > 0x7e }) >= 0 {
		return errors.New("web_password must contain only printable ASCII without whitespace")
	}
	if IsWeakSecret(password) {
		return errors.New("web_password is a known/default weak value")
	}
	return nil
}
