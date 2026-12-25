# Eyrie vs Doctrine cards

- `features.json`: the feature comparison, the source of `docs/guides/eyrie-vs-doctrine.md`.
- `cards.html`: the eight cards, one per `?c=1` to `?c=8`, 1200 by 675 pixels.

To render a card, open it in a headless Chromium-based browser at twice the scale, then convert it to WebP in `docs/assets/comparison/`:

```bash
chrome --headless --hide-scrollbars --force-device-scale-factor=2 --window-size=1200,675 \
  --screenshot=card.png 'file:///path/to/cards.html?c=1'
cwebp -q 90 card.png -o docs/assets/comparison/eyrie-vs-doctrine-1-writing-queries.webp
```

The figures of cards 2 and 3 come from `make bench`, the ones of card 4 from `make shop-bench`, or from the Benchmark workflow of GitHub Actions: update them, and `docs/benchmark.md`, after a new measure.
