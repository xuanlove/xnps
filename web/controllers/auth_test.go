package controllers

import (
	"os"
	"path/filepath"
	"strconv"
	"testing"
	"time"

	"ehang.io/nps/lib/crypt"
	"github.com/astaxie/beego"
)

func loadTestAuthKey(t *testing.T, authKey string) {
	t.Helper()
	conf := filepath.Join(t.TempDir(), "nps.conf")
	if err := os.WriteFile(conf, []byte("auth_key="+authKey+"\n"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := beego.LoadAppConfig("ini", conf); err != nil {
		t.Fatal(err)
	}
}

func TestValidAuthSignature(t *testing.T) {
	const key = "StrongAuditKey123"
	loadTestAuthKey(t, key)

	now := time.Now().Unix()
	validSig := crypt.Md5(key + strconv.FormatInt(now, 10))
	if !validAuthSignature(validSig, now) {
		t.Fatal("valid signature should be accepted")
	}
	if validAuthSignature(crypt.Md5(strconv.FormatInt(now, 10)), now) {
		t.Fatal("empty-key signature must be rejected")
	}
	if validAuthSignature(validSig, now-30) {
		t.Fatal("expired signature must be rejected")
	}
	if validAuthSignature(validSig, now+30) {
		t.Fatal("future signature must be rejected")
	}
	if validAuthSignature("not-a-signature", now) {
		t.Fatal("malformed signature must be rejected")
	}
}

func TestValidAuthSignatureRejectsWeakConfigKey(t *testing.T) {
	const key = "xnps-docker-dev-key"
	loadTestAuthKey(t, key)

	now := time.Now().Unix()
	sig := crypt.Md5(key + strconv.FormatInt(now, 10))
	if validAuthSignature(sig, now) {
		t.Fatal("weak auth_key must never authenticate requests")
	}
}
