package controllers

import (
	"encoding/hex"
	"strconv"
	"time"

	"ehang.io/nps/lib/common"
	"ehang.io/nps/lib/crypt"
	"github.com/astaxie/beego"
)

type AuthController struct {
	beego.Controller
}

// hasAdminAccess 旧版 /auth/getauthkey 仅允许已登录管理员或携带有效签名的请求调用。
func (s *AuthController) hasAdminAccess() bool {
	if s.GetSession("isAdmin") == true {
		return true
	}
	timestamp, err := strconv.ParseInt(s.Ctx.Input.Query("timestamp"), 10, 64)
	if err != nil {
		return false
	}
	return validAuthSignature(s.GetString("auth_key"), timestamp)
}

func (s *AuthController) GetAuthKey() {
	m := make(map[string]interface{})
	defer func() {
		s.Data["json"] = m
		s.ServeJSON()
	}()
	// C1：不再允许未鉴权获取加密 auth_key；且必须使用非默认的 16 字节 auth_crypt_key。
	if !s.hasAdminAccess() {
		s.Ctx.Output.SetStatus(403)
		m["status"] = 0
		m["msg"] = "unauthorized"
		return
	}
	authKey := beego.AppConfig.String("auth_key")
	if err := common.ValidateAuthKey(authKey); err != nil {
		m["status"] = 0
		m["msg"] = "auth_key is not configured securely"
		return
	}
	cryptKey := beego.AppConfig.String("auth_crypt_key")
	if err := common.ValidateAuthCryptKey(cryptKey); err != nil {
		m["status"] = 0
		m["msg"] = "auth_crypt_key is not configured securely"
		return
	}
	b, err := crypt.AesGcmEncrypt([]byte(authKey), []byte(cryptKey))
	if err != nil {
		m["status"] = 0
		return
	}
	m["status"] = 1
	m["crypt_auth_key"] = hex.EncodeToString(b)
	m["crypt_type"] = "aes-128-gcm"
}

func (s *AuthController) GetTime() {
	m := make(map[string]interface{})
	m["time"] = time.Now().Unix()
	s.Data["json"] = m
	s.ServeJSON()
}
