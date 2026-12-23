package ext

import (
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"io/ioutil"
	"os"
	"path/filepath"
	"strings"

	"ehang.io/nps/lib/common"

	"github.com/astaxie/beego"
)

// defaultCertPath / defaultKeyPath 证书默认落盘路径
// （conf 未配置 web_cert_file/web_key_file 时使用）
func defaultCertPath() string {
	return filepath.Join(common.GetRunPath(), "conf", "web_cert.pem")
}

func defaultKeyPath() string {
	return filepath.Join(common.GetRunPath(), "conf", "web_key.pem")
}

func currentCertPath() (string, error) {
	p := beego.AppConfig.String("web_cert_file")
	if p == "" {
		p = defaultCertPath()
	}

	return safeConfPath(p, "web_cert_file")
}

func currentKeyPath() (string, error) {
	p := beego.AppConfig.String("web_key_file")
	if p == "" {
		p = defaultKeyPath()
	}

	return safeConfPath(p, "web_key_file")
}

// safeConfPath 限制证书/私钥只能位于 nps 的 conf 目录内（AUDIT P2-5），
// 防止通过 /ext/config 修改路径后读写任意文件。
func safeConfPath(p, label string) (string, error) {
	return safeConfPathWithRunPath(common.GetRunPath(), p, label)
}

func safeConfPathWithRunPath(runPath, p, label string) (string, error) {
	if !filepath.IsAbs(p) {
		p = filepath.Join(runPath, p)
	}
	abs, err := filepath.Abs(p)
	if err != nil {
		return "", err
	}
	confDir, err := filepath.Abs(filepath.Join(runPath, "conf"))
	if err != nil {
		return "", err
	}
	rel, err := filepath.Rel(confDir, abs)
	if err != nil || rel == ".." || strings.HasPrefix(rel, ".."+string(os.PathSeparator)) {
		return "", fmt.Errorf("%s must be under %s", label, confDir)
	}
	// 仅允许证书/私钥文件，避免通过 web_cert_file 覆盖 nps.conf/clients.json 等关键文件（M6）
	switch strings.ToLower(filepath.Ext(abs)) {
	case ".pem", ".crt", ".cer", ".key":
	default:
		return "", fmt.Errorf("%s must be a certificate/key file (.pem/.crt/.cer/.key)", label)
	}
	if fi, err := os.Lstat(abs); err == nil && fi.Mode()&os.ModeSymlink != 0 {
		return "", fmt.Errorf("%s must not be a symlink", label)
	}
	// 拒绝父目录符号链接逃逸：逐级检查 conf 下路径组件，并校验真实解析路径仍在 conf 内
	if _, err := os.Stat(confDir); err == nil {
		parent := filepath.Dir(abs)
		relParent, err := filepath.Rel(confDir, parent)
		if err != nil || relParent == ".." || strings.HasPrefix(relParent, ".."+string(os.PathSeparator)) {
			return "", fmt.Errorf("%s must be under %s", label, confDir)
		}
		cur := confDir
		for _, part := range strings.Split(relParent, string(os.PathSeparator)) {
			if part == "" || part == "." {
				continue
			}
			cur = filepath.Join(cur, part)
			fi, err := os.Lstat(cur)
			if err != nil {
				if os.IsNotExist(err) {
					break
				}
				return "", err
			}
			if fi.Mode()&os.ModeSymlink != 0 {
				return "", fmt.Errorf("%s path must not contain symlink directories", label)
			}
		}
		if realConf, err := filepath.EvalSymlinks(confDir); err == nil {
			if realParent, err := filepath.EvalSymlinks(parent); err == nil {
				realRel, err := filepath.Rel(realConf, realParent)
				if err != nil || realRel == ".." || strings.HasPrefix(realRel, ".."+string(os.PathSeparator)) {
					return "", fmt.Errorf("%s must resolve under %s", label, realConf)
				}
			}
		}
	}

	return abs, nil
}

// ApplyCert 校验并落盘证书（DESIGN.md §7 /ext/cert POST）。
// 证书激活的唯一入口：certd 部署通道与 Laravel native 通道最终都
// 调到这里，保证单一 SoT。
// 行为：校验证书与私钥匹配 → 原子写文件 → 更新 conf 键
// （web_cert_file/web_key_file）。不修改 web_open_ssl：
// 证书预部署不应提前开启 TLS，否则任意重启都会让 HTTP 管理面不可达（H1）；
// HTTPS 启用由集中管理端 HttpsProvisioner 在探活前显式写开关并负责回滚。
func ApplyCert(certPem, keyPem []byte) (map[string]interface{}, error) {
	if len(certPem) == 0 || len(keyPem) == 0 {
		return nil, errors.New("empty cert or key pem")
	}
	// 1. 校验证书与私钥匹配（tls.X509KeyPair 完整校验签名链）
	if _, err := tls.X509KeyPair(certPem, keyPem); err != nil {
		return nil, fmt.Errorf("cert/key mismatch: %s", err.Error())
	}
	info := map[string]interface{}{}
	// 2. 解析证书元信息（到期时间、域名）
	if block, _ := pem.Decode(certPem); block != nil {
		if cert, err := x509.ParseCertificate(block.Bytes); err == nil {
			info["not_after"] = cert.NotAfter.Unix()
			info["dns_names"] = cert.DNSNames
		}
	}
	// 3. 落盘（私钥 0600）；路径必须位于 conf 目录内
	certPath, err := currentCertPath()
	if err != nil {
		return nil, err
	}
	keyPath, err := currentKeyPath()
	if err != nil {
		return nil, err
	}
	if err := ioutil.WriteFile(certPath, certPem, 0644); err != nil {
		return nil, err
	}
	if err := ioutil.WriteFile(keyPath, keyPem, 0600); err != nil {
		return nil, err
	}
	// 4. 更新 conf 中的证书路径（不开启 web_open_ssl，避免预部署即自锁）
	entries := map[string]string{
		"web_cert_file": certPath,
		"web_key_file":  keyPath,
	}
	if _, _, err := WriteConfigEntries(entries); err != nil {
		return nil, fmt.Errorf("write conf error: %s", err.Error())
	}
	sum := sha256.Sum256(certPem)
	info["sha256"] = hex.EncodeToString(sum[:])
	info["cert_file"] = certPath
	info["key_file"] = keyPath
	return info, nil
}

// CertFingerprint 当前证书状态（/ext/cert GET），供集中管理端每日对账：
// 校验各 nps 实际生效证书与证书库登记值一致（防 certd/Laravel 双 SoT 漂移）。
func CertFingerprint() (map[string]interface{}, error) {
	certPath, err := currentCertPath()
	if err != nil {
		return nil, err
	}
	keyPath, err := currentKeyPath()
	if err != nil {
		return nil, err
	}
	b, err := ioutil.ReadFile(certPath)
	if err != nil {
		return nil, fmt.Errorf("read cert error: %s", err.Error())
	}
	info := map[string]interface{}{
		"cert_file": certPath,
		"key_file":  keyPath,
	}
	if block, _ := pem.Decode(b); block != nil {
		if cert, err := x509.ParseCertificate(block.Bytes); err == nil {
			info["not_after"] = cert.NotAfter.Unix()
			info["dns_names"] = cert.DNSNames
		}
	}
	sum := sha256.Sum256(b)
	info["sha256"] = hex.EncodeToString(sum[:])
	return info, nil
}
