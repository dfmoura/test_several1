import { useEffect, useState } from 'react'
import QRCode from 'qrcode'

type Props = {
  otpauthUri: string
  size?: number
}

/** QR local (sem API externa) — ADR-019. */
export function OtpQr({ otpauthUri, size = 260 }: Props) {
  const [dataUrl, setDataUrl] = useState<string | null>(null)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    let cancelled = false
    setFailed(false)
    setDataUrl(null)
    QRCode.toDataURL(otpauthUri, {
      width: size,
      margin: 3,
      color: { dark: '#1a2420', light: '#ffffff' },
      errorCorrectionLevel: 'H',
    })
      .then((url) => {
        if (!cancelled) setDataUrl(url)
      })
      .catch(() => {
        if (!cancelled) setFailed(true)
      })
    return () => {
      cancelled = true
    }
  }, [otpauthUri, size])

  if (failed) {
    return (
      <p className="muted tiny">
        Não foi possível gerar o QR. Use a chave manual abaixo no Authenticator.
      </p>
    )
  }

  if (!dataUrl) {
    return <p className="muted tiny">Gerando QR…</p>
  }

  return (
    <img
      className="mfa-qr"
      src={dataUrl}
      width={size}
      height={size}
      alt="QR Code para Google Authenticator"
    />
  )
}
