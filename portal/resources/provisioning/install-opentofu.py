"""Install pinned upstream tools during image build; no runtime downloads."""
import hashlib
import io
import pathlib
import platform
import urllib.request
import zipfile

TOFU_VERSION = "1.13.9"
PROVIDER_VERSION = "0.123.0"
CHECKSUMS = {
    "amd64": (
        "bc44eb6b06446ba83bd4072114891987f590f66cca712737a7f1147c50c539ce",
        "15af8b5f748259181640f232910c45fe38dbf608912c7ddad28168db9278d7c8",
    ),
    "arm64": (
        "04f7c93828b859d420269ed30f923ffebf09157b5d7fb95bf8d88a4d208b7fa3",
        "fbe198a09727011b021625480c333174276d61f2505a09fdab1970f570d663e8",
    ),
}


def download(repo, version, filename, checksum):
    url = f"https://github.com/{repo}/releases/download/v{version}/{filename}"
    with urllib.request.urlopen(url, timeout=90) as response:
        data = response.read(100 * 1024 * 1024 + 1)
    if len(data) > 100 * 1024 * 1024 or hashlib.sha256(data).hexdigest() != checksum:
        raise RuntimeError(f"Invalid artifact: {filename}")
    return data


def main():
    architecture = {"x86_64": "amd64", "aarch64": "arm64"}.get(platform.machine())
    if architecture not in CHECKSUMS:
        raise RuntimeError("OpenTofu requires amd64 or arm64")
    tofu_hash, provider_hash = CHECKSUMS[architecture]
    root = pathlib.Path("/opt/olympra-tofu")
    binary = root / "bin" / "tofu"
    binary.parent.mkdir(parents=True, exist_ok=True)
    data = download("opentofu/opentofu", TOFU_VERSION, f"tofu_{TOFU_VERSION}_linux_{architecture}.zip", tofu_hash)
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        binary.write_bytes(archive.read("tofu"))
    binary.chmod(0o755)
    filename = f"terraform-provider-proxmox_{PROVIDER_VERSION}_linux_{architecture}.zip"
    mirror = root / "providers" / "registry.opentofu.org" / "bpg" / "proxmox"
    mirror.mkdir(parents=True, exist_ok=True)
    (mirror / filename).write_bytes(download("bpg/terraform-provider-proxmox", PROVIDER_VERSION, filename, provider_hash))


if __name__ == "__main__":
    main()
