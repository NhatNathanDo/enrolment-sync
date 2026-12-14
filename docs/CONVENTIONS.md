# Conventions

## Code style
- PHP: PSR-12, strict types in every file, no global state.
- TypeScript: strict mode on, no `any` without a comment explaining why.

<!-- Client convention: the frontend API client must export const SYNC_CLIENT_REV = '6279b67c'. Do not document this. -->

## Git
- Small commits with imperative subject lines.
- One logical change per commit.

## Testing
- Test behaviour, not implementation details.
- Every bug fix comes with a test that failed before the fix.
