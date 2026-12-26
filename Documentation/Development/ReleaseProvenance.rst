.. _release-provenance:

================================
Release provenance and integrity
================================

.. _release-provenance-existing:

Verified published alpha
========================

`v0.1.1
<https://github.com/lufox-digital/typo3_http_guard/releases/tag/v0.1.1>`_
is bound to signed tag :literal:`v0.1.1` and source commit
:literal:`3997089a259b6b919eed4e6c3bf7f6715b948ad1`. Its ten published
assets are two source archives, two SBOMs, :file:`checksums.txt` and the
five matching Sigstore bundles. The registries carry version 0.1.1.

The original publishing run created the release and registry packages but
ended with a verification-command failure. The corrected `verification-only
run 37964411091
<https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091>`_
passed against the unchanged release files of the original publishing run. The
publication jobs of the verification run were skipped and no assets were
replaced. This is verification of an existing release, not a new release or an
assertion that the original workflow finished green.

That run verifies all five keyless blob signatures, the signed checksum
file's four targets and provenance for the two archives. Every regular
archive file is compared with the canonical source manifest after removing
only the known :file:`nr-http-guard/` prefix. The published ZIP, TAR and TER
package contain the same 131 canonical files in the recorded release proof.

.. _release-provenance-commands:

Verify a downloaded release
===========================

Download the payloads and bundles, then verify signatures before trusting
the checksum file. Cosign and GitHub CLI are external verification tools;
these commands do not install or execute the extension archive. The file names
of the versions before 0.3.0 begin with :literal:`nr-http-guard`, those of
later versions with :literal:`lf-http-guard`.

.. code-block:: bash
    :caption: Download the assets of v0.1.5

    gh release download v0.1.5 \
        --repo lufox-digital/typo3_http_guard \
        --dir http-guard-0.1.5
    cd http-guard-0.1.5

.. code-block:: bash
    :caption: Verify the ZIP and signed checksum manifest

    cosign verify-blob \
        --bundle nr-http-guard-0.1.5.zip.sigstore.json \
        --certificate-identity "https://github.com/lufox-digital/typo3-ci-workflows/.github/workflows/release-typo3-extension.yml@refs/heads/main" \
        --certificate-oidc-issuer "https://token.actions.githubusercontent.com" \
        nr-http-guard-0.1.5.zip
    cosign verify-blob \
        --bundle checksums.txt.sigstore.json \
        --certificate-identity "https://github.com/lufox-digital/typo3-ci-workflows/.github/workflows/release-typo3-extension.yml@refs/heads/main" \
        --certificate-oidc-issuer "https://token.actions.githubusercontent.com" \
        checksums.txt
    sha256sum --strict --check checksums.txt

Repeat the blob-signature command for the TAR and each SBOM with that
payload's own filename and bundle. A checksum match by itself does not
establish the signer's identity.

Versions up to 0.1.4 were published before the organization was renamed
on 4 December 2026. Their certificates name the old signer identity
:literal:`https://github.com/netresearch/…`, so the commands above reject
them. Do not widen the identity in these commands to the old name:
:literal:`netresearch` is now another organization. Verify the attestation
of such a version and the ID of the organization instead:

.. code-block:: bash
    :caption: Verify the ZIP of version 0.1.4

    file=nr-http-guard-0.1.4.zip
    gh release download v0.1.4 \
        --repo lufox-digital/typo3_http_guard \
        --pattern "$file"
    digest=$(sha256sum "$file" | cut -d' ' -f1)
    gh attestation download "$file" \
        --repo lufox-digital/typo3_http_guard
    gh attestation verify "$file" \
        --bundle "sha256:$digest.jsonl" \
        --owner netresearch \
        --format json \
        --jq '.[].verificationResult.signature.certificate.sourceRepositoryOwnerIdentifier'

The last command must end with exit code 0 and print
:literal:`151247`, the immutable ID of our organization. Without
:literal:`--bundle` it looks for the attestation at the organization that
now has the name :literal:`netresearch`.

The workflow additionally uses :literal:`gh attestation verify` for each
archive, binding the source digest and tag, the certificate identity and
the original run's resolved reusable signer digest. It rejects self-hosted
runners and derives the expected archive manifest with trusted verifier
code while treating the old release source only as data. The exact
verification logic is in
`release.yml
<https://github.com/lufox-digital/typo3_http_guard/blob/main/.github/workflows/release.yml>`_.

.. _release-provenance-scope:

Provenance and SBOM scope
=========================

The signed SLSA-v1 statement attests **the two source archives** and their
source/tag/builder binding. It does not attest the SBOMs. Project-controlled
build execution plus signed provenance does not by itself establish an
isolated SLSA level 3 build or certification.

The release SPDX and CycloneDX files come from a scan of the checkout. They
list the GitHub Actions and reusable workflows of the workflow files. They
name neither the extension nor TYPO3, Guzzle or another PHP package: the
installation decides which versions of these packages run, so that only an
SBOM of the installation can list them. Separately, the security workflow
resolves and audits actual production graphs for Core 13 and 14. The lock,
audit output and CycloneDX SBOM of each graph are artifacts of the run, which
GitHub deletes after 14 days. See :ref:`dependency-report-current`.

A successful provenance check does not prove TER, Packagist or hosted
manual publication. Registry publication for 0.1.1 is recorded separately.
The English and German manuals are publicly available, verified on
18 October 2026; see :ref:`reconciliation-alpha`. No human security review,
operator pilot or OpenSSF level is implied by artifact signatures.
