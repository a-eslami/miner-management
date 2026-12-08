# Common-password list: source and licence

`common-passwords.txt` in this folder is a filtered copy of the SecLists list of the 1,000,000 most
common passwords from the xato.net ten-million-password dataset (requirement 10.9, design ADR-35,
updated 2026-12-08). Only entries of 12 or more characters are kept, because the application
already refuses shorter passwords (1.3). `App\Rules\NotCommonPassword` reads it from disk; the
application never fetches it or any other list over the network.

## Source

- Project: SecLists, https://github.com/danielmiessler/SecLists
- File: `Passwords/Common-Credentials/xato-net-10-million-passwords-1000000.txt`
  - This is the list older SecLists versions published as
    `Passwords/Common-Credentials/10-million-password-list-top-1000000.txt`. Commit
    `4ff3ff8ef6b1c429db800e4a9b9deeac7425c5b6` (2025-05-08) removed the
    `10-million-password-list-*` files as duplicates of the `xato-net-10-million-passwords*` files.
  - The file last changed in commit `c205c36a445bff37f8e58a9ec829105cd4975c58` (2025-05-08), which
    moved it from `Passwords/` into `Passwords/Common-Credentials/`.
- Commit: `3c739ce9a4d12916fad711ff0ec2dedbce0d12a1` (master on 2026-12-08)
- Download URL: https://raw.githubusercontent.com/danielmiessler/SecLists/3c739ce9a4d12916fad711ff0ec2dedbce0d12a1/Passwords/Common-Credentials/xato-net-10-million-passwords-1000000.txt
- Retrieved: 2026-12-08
- Downloaded file: 8,557,632 bytes, 1,000,000 lines (one of them blank), LF line endings.
  - SHA-256: `424a3e03a17df0a2bc2b3ca749d81b04e79d59cb7aeec8876a5a3f308d0caf51`
  - Git blob SHA-1: `e5e73232c8f4f53edfe9c0fd699f415da8a336e3`, the same as the GitHub API reports
    for this path at the pinned commit.

## Filter applied

1. Split the downloaded file into lines on LF; a trailing CR would be removed with the line ending
   (the downloaded file has none).
2. Drop blank lines.
3. Keep only lines with `mb_strlen($line, 'UTF-8') >= 12`. Each kept line is otherwise unchanged,
   byte for byte: no trimming, no case change.
4. Remove case-insensitive duplicates (compared with `mb_strtolower($line, 'UTF-8')`), keeping the
   first, that is the most common, spelling. 150 lines were removed.
5. Write the result in the source order, one entry per line, LF line endings, a final LF and no
   blank lines.

## Result

- `common-passwords.txt`: 46,146 entries, 674,833 bytes.
- Every entry is 12 to 39 characters of printable ASCII (`0x20` to `0x7E`); none contains
  whitespace.
- SHA-256: `b598c8021dc44336d2b76c2375ced2e75e98208d1e9b229d878c5318eadc39d3`

To update it, download the same file at a newer commit, apply the same filter, and update the
commit, URL, counts and checksums above.

## Licence

The list is distributed under the MIT License. The licence text below is copied from
https://github.com/danielmiessler/SecLists/blob/3c739ce9a4d12916fad711ff0ec2dedbce0d12a1/LICENSE

```
MIT License

Copyright (c) 2018 Daniel Miessler

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
