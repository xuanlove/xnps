package ext

import (
	"os"
	"path/filepath"
	"testing"

	"ehang.io/nps/lib/common"
)

func TestSafeConfPath(t *testing.T) {
	okPath := filepath.Join(common.GetRunPath(), "conf", "web_cert.pem")
	if _, err := safeConfPath(okPath, "web_cert_file"); err != nil {
		t.Fatalf("conf path should be allowed: %v", err)
	}

	for _, p := range []string{
		"/etc/passwd",
		"../../etc/passwd",
		filepath.Join(common.GetRunPath(), "web", "x.pem"),
		filepath.Join(common.GetRunPath(), "conf", "nps.conf"),
		filepath.Join(common.GetRunPath(), "conf", "clients.json"),
		filepath.Join(common.GetRunPath(), "conf", "tasks.json"),
	} {
		if _, err := safeConfPath(p, "web_cert_file"); err == nil {
			t.Fatalf("path %s should be rejected", p)
		}
	}
}

func TestSafeConfPathRejectsSymlinkParent(t *testing.T) {
	root := t.TempDir()
	conf := filepath.Join(root, "conf")
	outside := filepath.Join(root, "outside")
	if err := os.MkdirAll(conf, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(outside, 0755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(conf, "evil")); err != nil {
		t.Skipf("symlink not supported: %v", err)
	}

	if _, err := safeConfPathWithRunPath(root, "conf/server.pem", "web_cert_file"); err != nil {
		t.Fatalf("normal conf path should be allowed: %v", err)
	}
	if _, err := safeConfPathWithRunPath(root, "conf/evil/x.pem", "web_cert_file"); err == nil {
		t.Fatal("symlink parent path must be rejected")
	}
}

func TestIsSensitiveKey(t *testing.T) {
	cases := map[string]bool{
		"web_password":           true,
		"auth_key":               true,
		"auth_crypt_key":         true,
		"public_vkey":            true,
		"certd_token":            true,
		"web_key_file":           false,
		"https_default_key_file": false,
		"log_level":              false,
	}
	for key, want := range cases {
		if got := isSensitiveKey(key); got != want {
			t.Fatalf("isSensitiveKey(%q)=%v, want %v", key, got, want)
		}
	}
}
