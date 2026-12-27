# 0006: Offline first, with measured limits in CI

Status: accepted, December 2026

## Problem

A service that needs a key, a graphics card or a provider in the cloud is hard to test, changes its answers without notice and sends texts of patients out of the clinic.

## Decision

- By default the service uses fixed rules and searches with words and numbers. The same input gives the same answer, without a language model, a key or a network.
- A model of Ollama or another server with the OpenAI chat interface is an option. An address outside of the private network needs one more switch, also if a local Ollama passes the question on to a cloud.
- Three programs measure the search, the attacks and the photos with invented cases, and CI fails below a fixed limit. A fourth one compares the published numbers in [`docs/benchmarks/`](../benchmarks/README.md) with the measurement, so nobody can type a better number.
- Weak places are published next to the good ones. Questions and pictures that were used to tune are named as such.
- Tests that try to reach another computer fail.

## What it costs

- The search finds less than one with a large model: the right passage is among the first five for 0.846 of the held-out questions.
- All cases are invented. The numbers protect against getting worse. They say nothing about real guidelines, photos of patients or a medical benefit.
- An honest number for a changed search needs new held-out questions.

## Where

`ai-service/src/matabe_ai/evaluation/`, `.github/workflows/ci.yml`.
