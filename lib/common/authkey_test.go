package common

import "testing"

func TestValidateAuthKey(t *testing.T) {
	valid := []string{
		"0123456789abcdef",
		"Kq9vX2mN8sP4tR7w",
		"a-very-long-random-auth-key-2026",
	}
	for _, key := range valid {
		if err := ValidateAuthKey(key); err != nil {
			t.Fatalf("ValidateAuthKey(%q) unexpected error: %v", key, err)
		}
	}

	invalid := []string{
		"",
		"short",
		"123456789012345",
		"0123456789abcdef ",
		"0123456789abcde\n",
		"test",
		"test-auth-key",
		"xnps-docker-dev-key",
		"1234567812345678",
		"0123456789abcdef\t",
		"aaaaaaaaaaaaaaaa",
		"abababababababab",
	}
	for _, key := range invalid {
		if err := ValidateAuthKey(key); err == nil {
			t.Fatalf("ValidateAuthKey(%q) expected error", key)
		}
	}
}

func TestValidateWebPassword(t *testing.T) {
	if err := ValidateWebPassword("", ""); err != nil {
		t.Fatalf("explicit no-auth mode should be allowed: %v", err)
	}
	for _, pair := range [][2]string{
		{"admin", "StrongPass123!"},
		{"ops", "Kq9vX2mN8sP4tR7w"},
	} {
		if err := ValidateWebPassword(pair[0], pair[1]); err != nil {
			t.Fatalf("ValidateWebPassword(%q,%q) unexpected error: %v", pair[0], pair[1], err)
		}
	}
	for _, pair := range [][2]string{
		{"admin", ""},
		{"admin", "123"},
		{"admin", "admin12345"},
		{"admin", "xnps-docker-admin"},
		{"admin", "short"},
		{"admin", "12345678"},
		{"admin", "pass word"},
	} {
		if err := ValidateWebPassword(pair[0], pair[1]); err == nil {
			t.Fatalf("ValidateWebPassword(%q,%q) expected error", pair[0], pair[1])
		}
	}
}

func TestValidateAuthCryptKey(t *testing.T) {
	if err := ValidateAuthCryptKey("k9Q2mX7pL4vR8sT1"); err != nil {
		t.Fatalf("unexpected error for strong crypt key: %v", err)
	}
	for _, key := range []string{"", "short", "1234567812345678", "12345678901234567"} {
		if err := ValidateAuthCryptKey(key); err == nil {
			t.Fatalf("ValidateAuthCryptKey(%q) expected error", key)
		}
	}
}
