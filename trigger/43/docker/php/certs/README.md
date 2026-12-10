# CAs extras (trust store da imagem PHP)

## `ac-serpro-ar46-ov-tls-ca-2025.crt`

Intermediária **AC SERPRO AR46 OV TLS CA 2025** (emissora dos hosts
`hom1.nfe.fazenda.gov.br` / `www1.nfe.fazenda.gov.br`).

O Ambiente Nacional envia só o certificado folha; sem esta intermediária o
cURL falha com `unable to get local issuer certificate` mesmo com
`ca-certificates` atualizado (raiz GlobalSign R46 já está no Debian).

Fonte (AIA do leaf): `http://secure.globalsign.com/cacert/acserproar46ovtlsca2025.crt`

Instalação: `Dockerfile` copia para `/usr/local/share/ca-certificates/` e
roda `update-ca-certificates`. **Nunca** desligar `SSL_VERIFYPEER`.
