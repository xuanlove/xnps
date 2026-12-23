# web api

需要在`nps.conf`中配置`auth_key`（至少 16 位随机可见 ASCII 字符，例如 `openssl rand -hex 24`）；空值或已知默认弱值会拒绝启动。
## webAPI验证说明
- 采用auth_key的验证方式
- 在提交的每个请求后面附带两个参数，`auth_key` 和`timestamp`

```
auth_key的生成方式为：md5(配置文件中的auth_key+当前时间戳)
```

```
timestamp为当前时间戳
```
```
curl --request POST \
  --url http://127.0.0.1:8080/client/list \
  --data 'auth_key=2a0000d9229e7dbcf79dd0f5e04bb084&timestamp=1553045344&start=0&limit=10'
```
**注意：** 为保证安全，时间戳的有效范围为20秒内，所以每次提交请求必须重新生成。

## 获取服务端时间
由于服务端与api请求的客户端时间差异不能太大，所以提供了一个可以获取服务端时间的接口

```
POST /auth/gettime
```

## 获取服务端authKey（旧版兼容，默认禁用）

`POST /auth/getauthkey` 仅允许已登录管理员或携带有效签名的请求调用；且必须配置非默认的 16 字节 `auth_crypt_key`，否则返回 `status=0`（默认配置已注释该键）。集中管理端直接持有 `auth_key`，无需调用此接口。

**注意：** nps配置文件中`auth_crypt_key`需为16位随机值（不要使用默认的 `1234567812345678`）
- 加密算法：AES-128-GCM（AEAD）
- `crypt_auth_key` 为十六进制编码的 `nonce(12字节) || ciphertext || tag(16字节)`
- 使用同一 16 字节 `auth_crypt_key` 解密，nonce 取前 12 字节

## 详细文档
- **[详见](webapi.md)** (感谢@avengexyz)
