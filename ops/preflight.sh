#!/usr/bin/env bash
olympra_valid_fqdn() {
  local value=$1 label
  local -a labels
  [[ ${#value} -le 253 && $value == *.* && $value != *. ]] || return 1
  IFS=. read -r -a labels <<< "$value"
  for label in "${labels[@]}"; do
    [[ ${#label} -ge 1 && ${#label} -le 63 && $label =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?$ ]] || return 1
  done
}
