package ext

import "testing"

func TestValidateValueRejectsConfigInjection(t *testing.T) {
	meta := confKeys["web_base_url"]
	for _, bad := range []string{
		"x\nallow_user_register=true",
		"x\r\nweb_open_ssl=false",
		"x\x00y",
		"x\ty",
	} {
		if err := validateValue("web_base_url", bad, meta); err == nil {
			t.Fatalf("value %q must be rejected", bad)
		}
	}

	if err := validateValue("web_base_url", "https://nps.example.com", meta); err != nil {
		t.Fatalf("normal string value rejected: %v", err)
	}
	if err := validateValue("allow_ports", "9001-9009,10001", confKeys["allow_ports"]); err != nil {
		t.Fatalf("normal allow_ports rejected: %v", err)
	}
}
